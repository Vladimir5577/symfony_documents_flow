<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Rest;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/rest/narde')]
final class RestNardeController extends AbstractController
{
    private const INITIAL_RATING = 1200;
    private const WAITING_CONDITION = "status = 'waiting' AND updated_at > CURRENT_TIMESTAMP -
        CASE WHEN mode = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END";

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[Route('', name: 'spa_api_rest_narde_state', methods: ['GET'])]
    public function state(#[CurrentUser] User $user): JsonResponse
    {
        $connection = $this->entityManager->getConnection();
        $userId = (int) $user->getId();
        $match = $this->findCurrent($connection, $userId);
        if ($match === false) {
            $match = $connection->fetchAssociative(
                "SELECT * FROM rest_narde_match WHERE (host_id = ? OR guest_id = ?) AND status = 'finished'
                ORDER BY updated_at DESC, code DESC LIMIT 1",
                [$userId, $userId],
            );
        } elseif ($match['mode'] === 'queue' && $match['status'] === 'waiting') {
            $connection->executeStatement(
                "UPDATE rest_narde_match SET updated_at = CURRENT_TIMESTAMP WHERE code = ? AND status = 'waiting'
                AND updated_at BETWEEN CURRENT_TIMESTAMP - INTERVAL '90 seconds' AND CURRENT_TIMESTAMP - INTERVAL '15 seconds'",
                [$match['code']],
            );
        }

        return $this->reply($match, $user);
    }

    #[Route('', name: 'spa_api_rest_narde_action', methods: ['POST'])]
    public function action(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $actionPayload = $request->toArray();
        $actionName = $actionPayload['action'] ?? '';
        if (!is_string($actionName)) {
            return $this->json(['error' => 'invalid_action'], 400);
        }

        $rawCode = $actionPayload['code'] ?? '';
        if (!is_string($rawCode)) {
            return $this->json(['error' => 'invalid_code'], 400);
        }
        $normalizedCode = strtoupper(trim($rawCode));
        if ($normalizedCode !== '' && !preg_match('/^[0-9A-F]{8}$/D', $normalizedCode)) {
            return $this->json(['error' => 'invalid_code'], 400);
        }

        $userId = (int) $user->getId();
        try {
            $match = $this->entityManager->getConnection()->transactional(
                fn (Connection $connection) => match ($actionName) {
                    'queue', 'private', 'bot', 'join' => $this->enter($connection, $userId, $actionName, $normalizedCode),
                    'cancel', 'roll', 'move', 'resign', 'timeout' => $this->play($connection, $userId, $actionName, $normalizedCode, $actionPayload),
                    default => throw new ConflictHttpException('invalid_action'),
                },
            );
        } catch (HttpExceptionInterface $error) {
            return $this->json(['error' => $error->getMessage()], $error->getStatusCode());
        }

        return $this->reply($match, $user);
    }

    private function findCurrent(Connection $connection, int $userId): array|false
    {
        return $connection->fetchAssociative(
            "SELECT * FROM rest_narde_match WHERE (host_id = ? OR guest_id = ?)
            AND (status = 'active' OR (" . self::WAITING_CONDITION . "))
            ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, updated_at DESC, code DESC LIMIT 1",
            [$userId, $userId],
        );
    }

    private function enter(Connection $connection, int $userId, string $actionName, string $code): array
    {
        if ($actionName === 'join' && $code === '') {
            throw new BadRequestHttpException('invalid_code');
        }

        $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtext('pulse_rest_narde_lobby'))");
        $current = $this->findCurrent($connection, $userId);
        if ($current !== false) {
            if ($actionName === 'join' && $current['code'] !== $code) {
                throw new ConflictHttpException('active_match_exists');
            }

            return $current;
        }

        $opponent = false;
        if ($actionName === 'join') {
            $opponent = $connection->fetchAssociative(
                "SELECT * FROM rest_narde_match WHERE code = ? AND mode = 'private' AND " . self::WAITING_CONDITION . ' FOR UPDATE',
                [$code],
            );
            if ($opponent === false) {
                throw new NotFoundHttpException('room_unavailable');
            }
        } elseif ($actionName === 'queue') {
            $opponent = $connection->fetchAssociative(
                "SELECT * FROM rest_narde_match WHERE mode = 'queue' AND " . self::WAITING_CONDITION . '
                ORDER BY updated_at, code LIMIT 1 FOR UPDATE',
            );
        }
        if ($opponent !== false) {
            $state = LongNarde::start();

            return $connection->fetchAssociative(
                "UPDATE rest_narde_match SET guest_id = ?, status = 'active', state = ?, version = version + 1,
                updated_at = CURRENT_TIMESTAMP WHERE code = ? RETURNING *",
                [$userId, json_encode($state, JSON_THROW_ON_ERROR), $opponent['code']],
            );
        }

        $connection->executeStatement(
            "DELETE FROM rest_narde_match WHERE status = 'waiting'
            AND updated_at <= CURRENT_TIMESTAMP -
                CASE WHEN mode = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END",
        );
        $state = LongNarde::start();
        if ($actionName === 'bot') {
            $state = LongNarde::computerTurn($state);
        }
        do {
            $match = $connection->fetchAssociative(
                'INSERT INTO rest_narde_match (code, host_id, mode, status, state, version, updated_at)
                VALUES (?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP) ON CONFLICT (code) DO NOTHING RETURNING *',
                [
                    strtoupper(bin2hex(random_bytes(4))),
                    $userId,
                    $actionName,
                    $actionName === 'bot' ? 'active' : 'waiting',
                    json_encode($state, JSON_THROW_ON_ERROR),
                ],
            );
        } while ($match === false);

        return $match;
    }

    private function play(Connection $connection, int $userId, string $actionName, string $code, array $actionPayload): array|false
    {
        if ($code === '') {
            throw new BadRequestHttpException('invalid_code');
        }

        $match = $connection->fetchAssociative(
            'SELECT * FROM rest_narde_match WHERE code = ? AND (host_id = ? OR guest_id = ?) FOR UPDATE',
            [$code, $userId, $userId],
        );
        if ($match === false) {
            throw new NotFoundHttpException('room_unavailable');
        }
        if ($match['status'] === 'finished') {
            return $match;
        }
        if (($actionPayload['version'] ?? null) !== (int) $match['version']) {
            throw new ConflictHttpException('match_changed');
        }
        if ($actionName === 'cancel' && $match['status'] === 'waiting') {
            $connection->delete('rest_narde_match', ['code' => $code]);

            return false;
        }
        if ($match['status'] !== 'active') {
            throw new ConflictHttpException('match_changed');
        }

        $state = json_decode($match['state'], true, 512, JSON_THROW_ON_ERROR);
        $side = (int) $match['host_id'] === $userId ? 0 : 1;
        if ($actionName === 'resign' || $actionName === 'timeout') {
            if ($actionName === 'timeout' && ($match['mode'] === 'bot' || $state['turn'] === $side
                || !$this->timeoutElapsed($connection, $code))) {
                throw new ConflictHttpException('timeout_unavailable');
            }
            $state['winner'] = $actionName === 'resign' ? 1 - $side : $side;
            $state['reason'] = $actionName === 'resign' ? 'resigned' : 'timeout';
            $state['pointsWon'] = 1;
            $state['dice'] = [];
        } elseif ($state['turn'] !== $side) {
            throw new ConflictHttpException('not_your_turn');
        } elseif ($actionName === 'roll' && $state['dice'] === []) {
            $state['botRolled'] = [];
            $state['botMoves'] = [];
            $state = LongNarde::roll($state);
        } elseif ($actionName === 'move') {
            $candidateMove = [
                'from' => $actionPayload['from'] ?? null,
                'to' => $actionPayload['to'] ?? null,
                'die' => $actionPayload['die'] ?? null,
            ];
            if (!in_array($candidateMove, LongNarde::legalMoves($state), true)) {
                throw new ConflictHttpException('illegal_move');
            }
            $state = LongNarde::move($state, $candidateMove);
        } else {
            throw new ConflictHttpException('match_changed');
        }

        if ($match['mode'] === 'bot') {
            $state = LongNarde::computerTurn($state);
        }
        if ($state['winner'] !== null && $match['mode'] === 'queue') {
            $pointsWon = isset($state['pointsWon']) && is_int($state['pointsWon']) ? $state['pointsWon'] : 1;
            $state['ratingDelta'] = $this->rate(
                $connection,
                [(int) $match['host_id'], (int) $match['guest_id']],
                (int) $state['winner'],
                $pointsWon,
            );
        }

        return $connection->fetchAssociative(
            'UPDATE rest_narde_match SET status = ?, state = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
            WHERE code = ? RETURNING *',
            [$state['winner'] === null ? 'active' : 'finished', json_encode($state, JSON_THROW_ON_ERROR), $code],
        );
    }

    private function timeoutElapsed(Connection $connection, string $code): bool
    {
        return (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM rest_narde_match WHERE code = ? AND updated_at <= CURRENT_TIMESTAMP - INTERVAL '2 minutes'",
            [$code],
        ) > 0;
    }

    private function rate(Connection $connection, array $users, int $winner, int $pointsWon): array
    {
        $orderedUserIds = $users;
        sort($orderedUserIds, SORT_NUMERIC);
        $ratings = [];
        foreach ($orderedUserIds as $ratedUserId) {
            $connection->executeStatement(
                "INSERT INTO rest_game_score (user_id, game, score, updated_at) VALUES (?, 'backgammon', ?, CURRENT_TIMESTAMP)
                ON CONFLICT (user_id, game) DO NOTHING",
                [$ratedUserId, self::INITIAL_RATING],
            );
            $ratings[$ratedUserId] = (int) $connection->fetchOne(
                "SELECT score FROM rest_game_score WHERE user_id = ? AND game = 'backgammon' FOR UPDATE",
                [$ratedUserId],
            );
        }
        $expected = 1 / (1 + 10 ** (($ratings[$users[1]] - $ratings[$users[0]]) / 400));
        $kFactor = $pointsWon >= 2 ? 44 : 32;
        $delta = (int) round($kFactor * (($winner === 0 ? 1 : 0) - $expected));
        foreach ($users as $side => $ratedUserId) {
            $connection->executeStatement(
                "UPDATE rest_game_score SET score = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND game = 'backgammon'",
                [$ratings[$ratedUserId] + ($side === 0 ? $delta : -$delta), $ratedUserId],
            );
        }

        return [$delta, -$delta];
    }

    private function reply(array|false $match, User $user): JsonResponse
    {
        if ($match === false) {
            return $this->json(['match' => null], headers: ['Cache-Control' => 'no-store']);
        }

        $state = json_decode($match['state'], true, 512, JSON_THROW_ON_ERROR);
        $side = (int) $match['host_id'] === $user->getId() ? 0 : 1;
        $opponentId = $match[$side === 0 ? 'guest_id' : 'host_id'];
        $opponent = $opponentId === null ? null : $this->entityManager->find(User::class, (int) $opponentId);
        $opponentName = $opponent === null
            ? null
            : (trim($opponent->getLastname() . ' ' . $opponent->getFirstname()) ?: $opponent->getLogin());
        $legal = $match['status'] === 'active' && $side === $state['turn'] ? LongNarde::legalMoves($state) : [];

        return $this->json(['match' => [
            'code' => $match['code'],
            'mode' => $match['mode'],
            'status' => $match['status'],
            'version' => (int) $match['version'],
            'side' => $side,
            'opponent' => $match['mode'] === 'bot' ? 'Компьютер' : $opponentName,
            'turn' => $state['turn'],
            'points' => $state['points'],
            'off' => $state['off'],
            'dice' => $state['dice'],
            'rolled' => $state['rolled'],
            'legal' => $legal,
            'lastMoves' => $state['lastMoves'],
            'botRolled' => $state['botRolled'] ?? [],
            'botMoves' => $state['botMoves'] ?? [],
            'winner' => $state['winner'],
            'reason' => $state['reason'],
            'pointsWon' => $state['pointsWon'],
            'ratingDelta' => $state['ratingDelta'][$side] ?? null,
            'canClaim' => $match['status'] === 'active'
                && $match['mode'] !== 'bot'
                && $side !== $state['turn']
                && $this->timeoutElapsed($this->entityManager->getConnection(), $match['code']),
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
