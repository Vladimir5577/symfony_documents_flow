<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Rest;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/rest/hate/match')]
final class RestHateMatchController extends AbstractController
{
    private const GAME_KEY = 'hate';
    private const INITIAL_RATING = 1200;
    private const LOBBY_PUBLIC = 'public';
    private const LOBBY_PRIVATE = 'private';
    private const LOBBY_QUEUE = 'queue';
    private const MAX_TERRAIN_OPS = 2000;

    private const MODES = ['pvp_1v1', 'pvp_3p', 'pvp_4p', 'pvp_2v2'];
    private const RANKED_MODES = ['pvp_1v1', 'pvp_2v2'];
    private const MAPS = [
        'donetsk_city',
        'donbass_arena',
        'makeyevka',
        'gorlovka',
        'mariupol',
        'saur_mogila',
    ];
    private const SCHEMES = ['classic', 'pro', 'dsk_mayhem'];
    private const BOT_TEAM_LABELS = [
        0 => 'Отряд «Сисадмины ИИ»',
        1 => 'Отряд «Бэкенд ИИ»',
        2 => 'Отряд «DevOps ИИ»',
        3 => 'Отряд «QA-Автомат»',
    ];
    private const DEFAULT_TEAM_LABELS = [
        0 => 'IT-Отдел ДСК',
        1 => 'Серверная ДНР',
        2 => 'Код-Бригада',
        3 => 'Релиз-Группа',
    ];

    private const WAITING_CONDITION = "status = 'waiting' AND updated_at > CURRENT_TIMESTAMP -
        CASE WHEN state->>'lobby' = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?HubInterface $mercureHub = null,
    ) {
    }

    #[Route('/rooms', name: 'spa_api_rest_hate_match_rooms', methods: ['GET'])]
    public function rooms(#[CurrentUser] User $user): JsonResponse
    {
        $this->requireUserId($user);
        $connection = $this->entityManager->getConnection();

        $rows = $connection->fetchAllAssociative(
            "SELECT code, mode, map_id, scheme_id, slots, state, updated_at
            FROM rest_hate_match
            WHERE state->>'lobby' = 'public'
            AND " . self::WAITING_CONDITION . '
            ORDER BY updated_at DESC LIMIT 20',
        );

        $rooms = [];
        foreach ($rows as $row) {
            $slots = $this->decodeJson($row['slots']);
            $occupiedCount = 0;
            $hostName = '';
            foreach ($slots as $seat) {
                $isOccupied = (bool) $seat['isBot'] || $seat['userId'] !== null;
                if ($isOccupied) {
                    ++$occupiedCount;
                }
                if ((int) $seat['slotIndex'] === 0) {
                    $hostName = (string) $seat['name'];
                }
            }
            $seatCount = count($slots);
            if ($occupiedCount >= $seatCount) {
                continue;
            }
            $rooms[] = [
                'code' => (string) $row['code'],
                'mode' => (string) $row['mode'],
                'mapId' => (string) $row['map_id'],
                'schemeId' => (string) $row['scheme_id'],
                'hostName' => $hostName,
                'occupiedSlots' => $occupiedCount,
                'maxSlots' => $seatCount,
                'updatedAt' => (string) $row['updated_at'],
            ];
        }

        return $this->json(['rooms' => $rooms], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('', name: 'spa_api_rest_hate_match_state', methods: ['GET'])]
    public function state(#[CurrentUser] User $user): JsonResponse
    {
        $connection = $this->entityManager->getConnection();
        $userId = $this->requireUserId($user);
        $match = $this->findCurrentMatch($connection, $userId);

        if ($match === false) {
            $match = $connection->fetchAssociative(
                "SELECT * FROM rest_hate_match
                WHERE slots @> CAST(? AS jsonb) AND status = 'finished'
                ORDER BY updated_at DESC, code DESC LIMIT 1",
                [$this->userSeatFilter($userId)],
            );
        } elseif ($match['status'] === 'waiting') {
            $state = $this->decodeJson($match['state']);
            if (($state['lobby'] ?? null) === self::LOBBY_QUEUE) {
                $connection->executeStatement(
                    "UPDATE rest_hate_match SET updated_at = CURRENT_TIMESTAMP
                    WHERE code = ? AND status = 'waiting'
                    AND updated_at BETWEEN CURRENT_TIMESTAMP - INTERVAL '90 seconds' AND CURRENT_TIMESTAMP - INTERVAL '15 seconds'",
                    [$match['code']],
                );
            }
        }

        return $this->reply($match, $user);
    }

    #[Route('', name: 'spa_api_rest_hate_match_action', methods: ['POST'])]
    public function action(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $payload = $request->toArray();
        $action = $payload['action'] ?? '';
        if (!is_string($action)) {
            return $this->json(['error' => 'invalid_action'], Response::HTTP_BAD_REQUEST);
        }

        $rawCode = $payload['code'] ?? '';
        if (!is_string($rawCode)) {
            return $this->json(['error' => 'invalid_code'], Response::HTTP_BAD_REQUEST);
        }
        $code = strtoupper(trim($rawCode));
        if ($code !== '' && !preg_match('/^[0-9A-F]{8}$/D', $code)) {
            return $this->json(['error' => 'invalid_code'], Response::HTTP_BAD_REQUEST);
        }

        $userId = $this->requireUserId($user);
        $playerName = $this->formatUserName($user);

        if ($action === 'live_sync') {
            return $this->broadcastLiveSync($userId, $code, $payload);
        }

        $eventType = 'state';
        $eventExtra = [];

        try {
            $match = $this->entityManager->getConnection()->transactional(
                function (Connection $connection) use ($userId, $playerName, $action, $code, $payload, &$eventType, &$eventExtra): array|false {
                    if ($action === 'create' || $action === 'queue' || $action === 'join') {
                        $eventType = 'lobby';

                        return $this->enterMatch($connection, $userId, $playerName, $action, $code, $payload);
                    }

                    if (in_array($action, ['update_room', 'add_bot', 'remove_bot', 'start', 'cancel', 'fire', 'turn_commit', 'resign', 'timeout'], true)) {
                        $eventType = $action;

                        return $this->updateMatch($connection, $userId, $action, $code, $payload, $eventExtra);
                    }

                    throw new ConflictHttpException('invalid_action');
                },
            );
        } catch (HttpExceptionInterface $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        if (is_array($match) && isset($match['code'])) {
            $this->publishMatchUpdate(
                (string) $match['code'],
                (string) $match['status'],
                (int) $match['version'],
                $eventType,
                $eventExtra,
            );
        } elseif ($code !== '') {
            $this->publishMatchUpdate($code, 'cancelled', 0, 'cancelled', []);
        }

        return $this->reply($match, $user);
    }

    private function broadcastLiveSync(int $userId, string $code, array $payload): JsonResponse
    {
        if ($code === '') {
            return $this->json(['error' => 'invalid_code'], Response::HTTP_BAD_REQUEST);
        }

        $connection = $this->entityManager->getConnection();
        $match = $connection->fetchAssociative(
            "SELECT code, host_id, status, version, slots, COALESCE((state->>'activeSlot')::int, 0) AS active_slot
            FROM rest_hate_match
            WHERE code = ? AND status = 'active' AND slots @> CAST(? AS jsonb)",
            [$code, $this->userSeatFilter($userId)],
        );
        if ($match === false) {
            return $this->json(['ok' => false], Response::HTTP_NOT_FOUND);
        }

        $slots = $this->decodeJson($match['slots']);
        $mySeat = $this->findSeatByUserId($slots, $userId);
        if ($mySeat === null) {
            return $this->json(['ok' => false], Response::HTTP_FORBIDDEN);
        }

        $activeSlot = (int) ($match['active_slot'] ?? 0);
        $activeSeat = $this->findSeatByIndex($slots, $activeSlot);
        $isHost = (int) $match['host_id'] === $userId;
        $isAllowed = ((int) $mySeat['slotIndex'] === $activeSlot)
            || ($isHost && $activeSeat !== null && (bool) $activeSeat['isBot']);
        if (!$isAllowed) {
            return $this->json(['ok' => false], Response::HTTP_CONFLICT);
        }

        $frame = $payload['frame'] ?? null;
        if (!is_array($frame) || array_is_list($frame)) {
            return $this->json(['error' => 'invalid_frame'], Response::HTTP_BAD_REQUEST);
        }

        $this->publishMatchUpdate(
            $code,
            'active',
            (int) $match['version'],
            'live_sync',
            [
                'actorSlot' => $activeSlot,
                'frame' => $frame,
            ],
        );

        return $this->json(['ok' => true], headers: ['Cache-Control' => 'no-store']);
    }

    private function findCurrentMatch(Connection $connection, int $userId): array|false
    {
        return $connection->fetchAssociative(
            "SELECT * FROM rest_hate_match
            WHERE slots @> CAST(? AS jsonb)
            AND (status = 'active' OR (" . self::WAITING_CONDITION . "))
            ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, updated_at DESC, code DESC LIMIT 1",
            [$this->userSeatFilter($userId)],
        );
    }

    private function enterMatch(
        Connection $connection,
        int $userId,
        string $playerName,
        string $action,
        string $code,
        array $payload,
    ): array {
        if ($action === 'join' && $code === '') {
            throw new BadRequestHttpException('invalid_code');
        }

        $config = null;
        if ($action === 'create' || $action === 'queue') {
            $config = $this->parseCreateConfig($payload, $action);
        }

        $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtext('pulse_rest_hate_lobby'))");
        $currentMatch = $this->findCurrentMatch($connection, $userId);
        if ($currentMatch !== false) {
            $isDifferentJoinTarget = $action === 'join' && $currentMatch['code'] !== $code;
            $isCreatingWhileActive = ($action === 'create' || $action === 'queue')
                && $currentMatch['status'] === 'active';
            if ($isDifferentJoinTarget || $isCreatingWhileActive) {
                throw new ConflictHttpException('active_match_exists');
            }

            return $currentMatch;
        }

        $connection->executeStatement(
            "DELETE FROM rest_hate_match
            WHERE status = 'waiting'
            AND updated_at <= CURRENT_TIMESTAMP -
                CASE WHEN state->>'lobby' = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END",
        );

        $existingRoom = false;
        if ($action === 'join') {
            $existingRoom = $connection->fetchAssociative(
                "SELECT * FROM rest_hate_match
                WHERE code = ?
                AND state->>'lobby' IN ('private', 'public')
                AND " . self::WAITING_CONDITION . "
                AND slots @> '[{\"userId\":null,\"isBot\":false}]'::jsonb
                FOR UPDATE",
                [$code],
            );
            if ($existingRoom === false) {
                throw new NotFoundHttpException('room_unavailable');
            }
        } elseif ($action === 'queue') {
            $existingRoom = $connection->fetchAssociative(
                "SELECT * FROM rest_hate_match
                WHERE mode = ?
                AND state->>'lobby' = 'queue'
                AND " . self::WAITING_CONDITION . "
                AND slots @> '[{\"userId\":null,\"isBot\":false}]'::jsonb
                ORDER BY updated_at ASC, code ASC LIMIT 1 FOR UPDATE",
                [$config['mode']],
            );
        }

        if ($existingRoom !== false) {
            $slots = $this->decodeJson($existingRoom['slots']);
            $seatAssigned = false;
            foreach ($slots as &$seat) {
                if (!$seat['isBot'] && $seat['userId'] === null) {
                    $seat['userId'] = $userId;
                    $seat['name'] = $playerName;
                    $seatAssigned = true;
                    break;
                }
            }
            unset($seat);

            if (!$seatAssigned) {
                throw new NotFoundHttpException('room_unavailable');
            }

            $state = $this->decodeJson($existingRoom['state']);
            $isQueueFull = ($state['lobby'] ?? null) === self::LOBBY_QUEUE && !$this->hasOpenSeat($slots);
            $nextStatus = $isQueueFull ? 'active' : 'waiting';

            return $connection->fetchAssociative(
                'UPDATE rest_hate_match
                SET slots = CAST(? AS jsonb), status = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
                WHERE code = ? RETURNING *',
                [$this->encodeJson($slots), $nextStatus, $existingRoom['code']],
            );
        }

        $seed = random_int(1, 2147483647);
        $initialWind = $this->computeSeedWind($seed, 1);
        $slots = $this->buildInitialSlots($config['mode'], $userId, $playerName);
        $state = [
            'lobby' => $config['lobby'],
            'activeSlot' => 0,
            'roundNumber' => 1,
            'turnNumber' => 1,
            'wind' => $initialWind,
            'waterRise' => 0,
            'terrainOps' => [],
            'snapshot' => null,
            'lastAction' => null,
            'winnerTeam' => null,
            'reason' => null,
            'ratingDelta' => null,
        ];

        do {
            $createdMatch = $connection->fetchAssociative(
                "INSERT INTO rest_hate_match (
                    code, host_id, mode, map_id, scheme_id, status, seed, slots, state, version, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, 'waiting', ?, CAST(? AS jsonb), CAST(? AS jsonb), 1, CURRENT_TIMESTAMP
                ) ON CONFLICT (code) DO NOTHING RETURNING *",
                [
                    strtoupper(bin2hex(random_bytes(4))),
                    $userId,
                    $config['mode'],
                    $config['mapId'],
                    $config['schemeId'],
                    $seed,
                    $this->encodeJson($slots),
                    $this->encodeJson($state),
                ],
            );
        } while ($createdMatch === false);

        return $createdMatch;
    }

    private function updateMatch(
        Connection $connection,
        int $userId,
        string $action,
        string $code,
        array $payload,
        array &$eventExtra,
    ): array|false {
        if ($code === '') {
            throw new BadRequestHttpException('invalid_code');
        }

        $match = $connection->fetchAssociative(
            'SELECT * FROM rest_hate_match WHERE code = ? AND slots @> CAST(? AS jsonb) FOR UPDATE',
            [$code, $this->userSeatFilter($userId)],
        );
        if ($match === false) {
            throw new NotFoundHttpException('room_unavailable');
        }
        if ($match['status'] === 'finished') {
            return $match;
        }
        if (($payload['version'] ?? null) !== (int) $match['version']) {
            throw new ConflictHttpException('match_changed');
        }

        $slots = $this->decodeJson($match['slots']);
        $state = $this->decodeJson($match['state']);
        $isHost = (int) $match['host_id'] === $userId;

        if ($action === 'cancel') {
            if ($match['status'] !== 'waiting') {
                throw new ConflictHttpException('match_changed');
            }
            if ($isHost) {
                $connection->delete('rest_hate_match', ['code' => $code]);

                return false;
            }
            foreach ($slots as &$seat) {
                if ((int) ($seat['userId'] ?? -1) === $userId) {
                    $seat['userId'] = null;
                    $seat['name'] = '';
                    break;
                }
            }
            unset($seat);
            $connection->executeStatement(
                'UPDATE rest_hate_match SET slots = CAST(? AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE code = ?',
                [$this->encodeJson($slots), $code],
            );

            return false;
        }

        if ($action === 'update_room') {
            if ($match['status'] !== 'waiting') {
                throw new ConflictHttpException('match_changed');
            }
            if (!$isHost) {
                throw new AccessDeniedHttpException('host_only');
            }
            $nextMapId = is_string($payload['mapId'] ?? null) && in_array($payload['mapId'], self::MAPS, true)
                ? $payload['mapId']
                : (string) $match['map_id'];
            $nextSchemeId = is_string($payload['schemeId'] ?? null) && in_array($payload['schemeId'], self::SCHEMES, true)
                ? $payload['schemeId']
                : (string) $match['scheme_id'];

            return $connection->fetchAssociative(
                'UPDATE rest_hate_match
                SET map_id = ?, scheme_id = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
                WHERE code = ? RETURNING *',
                [$nextMapId, $nextSchemeId, $code],
            );
        }

        if ($action === 'add_bot' || $action === 'remove_bot' || $action === 'start') {
            if ($match['status'] !== 'waiting') {
                throw new ConflictHttpException('match_changed');
            }
            if (!$isHost) {
                throw new AccessDeniedHttpException('host_only');
            }

            $didAssignBot = false;
            if ($action === 'add_bot') {
                foreach ($slots as &$seat) {
                    if (!$seat['isBot'] && $seat['userId'] === null) {
                        $seat['isBot'] = true;
                        $seat['userId'] = null;
                        $seat['name'] = self::BOT_TEAM_LABELS[(int) $seat['slotIndex']] ?? 'Отряд ИИ';
                        $didAssignBot = true;
                        break;
                    }
                }
                unset($seat);
                if (!$didAssignBot) {
                    throw new ConflictHttpException('no_open_seat');
                }
                $nextStatus = 'waiting';
            } elseif ($action === 'remove_bot') {
                $didRemoveBot = false;
                for ($index = count($slots) - 1; $index >= 0; --$index) {
                    if ($slots[$index]['isBot']) {
                        $slots[$index]['isBot'] = false;
                        $slots[$index]['userId'] = null;
                        $slots[$index]['name'] = '';
                        $didRemoveBot = true;
                        break;
                    }
                }
                if (!$didRemoveBot) {
                    throw new ConflictHttpException('no_bot_seat');
                }
                $nextStatus = 'waiting';
            } else {
                foreach ($slots as &$seat) {
                    if (!$seat['isBot'] && $seat['userId'] === null) {
                        $seat['isBot'] = true;
                        $seat['userId'] = null;
                        $seat['name'] = self::BOT_TEAM_LABELS[(int) $seat['slotIndex']] ?? 'Отряд ИИ';
                        $didAssignBot = true;
                    }
                }
                unset($seat);
                $nextStatus = 'active';
            }

            if ($didAssignBot && ($state['lobby'] ?? null) === self::LOBBY_QUEUE) {
                $state['lobby'] = self::LOBBY_PRIVATE;
            }

            return $connection->fetchAssociative(
                'UPDATE rest_hate_match
                SET slots = CAST(? AS jsonb), state = CAST(? AS jsonb), status = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
                WHERE code = ? RETURNING *',
                [$this->encodeJson($slots), $this->encodeJson($state), $nextStatus, $code],
            );
        }

        if ($match['status'] !== 'active') {
            throw new ConflictHttpException('match_changed');
        }

        $mySeat = $this->findSeatByUserId($slots, $userId);
        if ($mySeat === null) {
            throw new NotFoundHttpException('room_unavailable');
        }
        $mySlot = (int) $mySeat['slotIndex'];
        $myTeam = (int) $mySeat['team'];

        if ($action === 'fire') {
            $state = $this->applyFireEvent($slots, $state, $mySlot, $isHost, $payload);
            $eventExtra = ['fire' => $state['lastAction']];
        } elseif ($action === 'turn_commit') {
            $state = $this->applyTurnCommit($slots, $state, $mySlot, $isHost, $payload, (int) $match['seed']);
        } elseif ($action === 'resign' || $action === 'timeout') {
            if ($action === 'timeout' && !$this->canClaimTimeout($connection, $match, $slots, $state, $userId, $myTeam)) {
                throw new ConflictHttpException('timeout_unavailable');
            }
            if ($action === 'resign') {
                $remainingHumanIds = [];
                $hasHumanTeammate = false;
                $opposingTeams = [];
                foreach ($slots as $seat) {
                    $seatUserId = $seat['userId'] === null ? null : (int) $seat['userId'];
                    $seatTeam = (int) $seat['team'];
                    if ($seatTeam !== $myTeam) {
                        $opposingTeams[$seatTeam] = true;
                    }
                    if (!$seat['isBot'] && $seatUserId !== null && $seatUserId !== $userId) {
                        $remainingHumanIds[] = $seatUserId;
                        if ($seatTeam === $myTeam) {
                            $hasHumanTeammate = true;
                        }
                    }
                }

                $canContinueMatch = ($state['lobby'] ?? null) !== self::LOBBY_QUEUE
                    && $remainingHumanIds !== []
                    && (count($opposingTeams) >= 2 || ($hasHumanTeammate && count($opposingTeams) >= 1));

                if ($canContinueMatch) {
                    foreach ($slots as &$seat) {
                        if ((int) $seat['slotIndex'] === $mySlot) {
                            $seat['isBot'] = true;
                            $seat['userId'] = null;
                            $seat['name'] = self::BOT_TEAM_LABELS[$mySlot] ?? 'Отряд ИИ';
                            break;
                        }
                    }
                    unset($seat);
                    $nextHostId = $isHost ? $remainingHumanIds[0] : (int) $match['host_id'];

                    return $connection->fetchAssociative(
                        'UPDATE rest_hate_match
                        SET host_id = ?, slots = CAST(? AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP
                        WHERE code = ? RETURNING *',
                        [$nextHostId, $this->encodeJson($slots), $code],
                    );
                }
            }

            $winnerTeam = $action === 'resign'
                ? $this->resolveFallbackWinnerTeam($slots, $myTeam)
                : $myTeam;
            $state['winnerTeam'] = $winnerTeam;
            $state['reason'] = $action === 'resign' ? 'resigned' : 'timeout';
        } else {
            throw new ConflictHttpException('invalid_action');
        }

        $nextStatus = $state['winnerTeam'] === null ? 'active' : 'finished';
        if (
            $state['winnerTeam'] !== null
            && ($state['lobby'] ?? null) === self::LOBBY_QUEUE
            && in_array($match['mode'], self::RANKED_MODES, true)
        ) {
            $ratingDelta = $this->updateRankedRatings($connection, $slots, (int) $state['winnerTeam']);
            if ($ratingDelta !== null) {
                $state['ratingDelta'] = $ratingDelta;
            }
        }

        return $connection->fetchAssociative(
            'UPDATE rest_hate_match
            SET status = ?, state = CAST(? AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP
            WHERE code = ? RETURNING *',
            [$nextStatus, $this->encodeJson($state), $code],
        );
    }

    private function applyFireEvent(
        array $slots,
        array $state,
        int $mySlot,
        bool $isHost,
        array $payload,
    ): array {
        $activeSlot = (int) $state['activeSlot'];
        $activeSeat = $this->findSeatByIndex($slots, $activeSlot);
        $isOwnTurn = $activeSlot === $mySlot;
        $isHostBotTurn = $isHost && $activeSeat !== null && (bool) $activeSeat['isBot'];
        if (!$isOwnTurn && !$isHostBotTurn) {
            throw new ConflictHttpException('not_your_turn');
        }

        $fire = $payload['fire'] ?? null;
        if (!is_array($fire) || array_is_list($fire)) {
            throw new BadRequestHttpException('invalid_fire');
        }
        $weaponId = $fire['weaponId'] ?? null;
        $unitId = $fire['unitId'] ?? null;
        if (!is_string($weaponId) || $weaponId === '' || !is_string($unitId) || $unitId === '') {
            throw new BadRequestHttpException('invalid_fire');
        }

        $fire['actorSlot'] = $activeSlot;
        $fire['turnNumber'] = (int) $state['turnNumber'];
        $state['lastAction'] = $fire;

        return $state;
    }

    private function applyTurnCommit(
        array $slots,
        array $state,
        int $mySlot,
        bool $isHost,
        array $payload,
        int $seed,
    ): array {
        $activeSlot = (int) $state['activeSlot'];
        $activeSeat = $this->findSeatByIndex($slots, $activeSlot);
        $isOwnTurn = $activeSlot === $mySlot;
        $isHostBotTurn = $isHost && $activeSeat !== null && (bool) $activeSeat['isBot'];
        if (!$isOwnTurn && !$isHostBotTurn) {
            throw new ConflictHttpException('not_your_turn');
        }

        $seatCount = count($slots);
        $nextActiveSlot = $payload['nextActiveSlot'] ?? null;
        $nextRoundNumber = $payload['nextRoundNumber'] ?? null;
        $nextTurnNumber = $payload['nextTurnNumber'] ?? null;
        $nextWaterRise = $payload['nextWaterRise'] ?? 0;
        $winnerTeam = $payload['winnerTeam'] ?? null;
        $reason = $payload['reason'] ?? null;
        $snapshot = $payload['snapshot'] ?? null;
        $newTerrainOps = $payload['terrainOps'] ?? [];

        if (!is_int($nextActiveSlot) || $nextActiveSlot < 0 || $nextActiveSlot >= $seatCount) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if (!is_int($nextRoundNumber) || $nextRoundNumber < (int) $state['roundNumber']) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if (!is_int($nextTurnNumber) || $nextTurnNumber <= (int) $state['turnNumber']) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if (!is_int($nextWaterRise) || $nextWaterRise < 0 || $nextWaterRise > 900) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if ($winnerTeam !== null && (!is_int($winnerTeam) || $winnerTeam < -1 || $winnerTeam > 3)) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if (!is_array($snapshot) || array_is_list($snapshot)) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }
        if (!is_array($newTerrainOps) || !array_is_list($newTerrainOps)) {
            throw new BadRequestHttpException('invalid_turn_commit');
        }

        $mergedOps = array_merge($state['terrainOps'] ?? [], $newTerrainOps);
        if (count($mergedOps) > self::MAX_TERRAIN_OPS) {
            $mergedOps = array_slice($mergedOps, -self::MAX_TERRAIN_OPS);
        }

        $state['activeSlot'] = $nextActiveSlot;
        $state['roundNumber'] = $nextRoundNumber;
        $state['turnNumber'] = $nextTurnNumber;
        $state['wind'] = $this->computeSeedWind($seed, $nextTurnNumber);
        $state['waterRise'] = $nextWaterRise;
        $state['terrainOps'] = $mergedOps;
        $state['snapshot'] = $snapshot;
        $state['lastAction'] = null;

        if ($winnerTeam !== null) {
            $state['winnerTeam'] = $winnerTeam;
            $state['reason'] = is_string($reason) && $reason !== '' ? $reason : 'elimination';
        }

        return $state;
    }

    private function parseCreateConfig(array $payload, string $action): array
    {
        $mode = $payload['mode'] ?? 'pvp_1v1';
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            throw new BadRequestHttpException('invalid_mode');
        }

        $mapId = $payload['mapId'] ?? 'donetsk_city';
        if (!is_string($mapId) || !in_array($mapId, self::MAPS, true)) {
            throw new BadRequestHttpException('invalid_map');
        }

        $schemeId = $payload['schemeId'] ?? 'classic';
        if (!is_string($schemeId) || !in_array($schemeId, self::SCHEMES, true)) {
            throw new BadRequestHttpException('invalid_scheme');
        }

        if ($action === 'queue') {
            $lobby = self::LOBBY_QUEUE;
        } else {
            $isPublic = (bool) ($payload['isPublic'] ?? true);
            $lobby = $isPublic ? self::LOBBY_PUBLIC : self::LOBBY_PRIVATE;
        }

        return [
            'mode' => $mode,
            'mapId' => $mapId,
            'schemeId' => $schemeId,
            'lobby' => $lobby,
        ];
    }

    private function buildInitialSlots(string $mode, int $hostUserId, string $hostName): array
    {
        if ($mode === 'pvp_1v1') {
            return [
                ['slotIndex' => 0, 'team' => 0, 'teamName' => self::DEFAULT_TEAM_LABELS[0], 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
                ['slotIndex' => 1, 'team' => 1, 'teamName' => self::DEFAULT_TEAM_LABELS[1], 'userId' => null, 'name' => '', 'isBot' => false],
            ];
        }

        if ($mode === 'pvp_3p') {
            return [
                ['slotIndex' => 0, 'team' => 0, 'teamName' => self::DEFAULT_TEAM_LABELS[0], 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
                ['slotIndex' => 1, 'team' => 1, 'teamName' => self::DEFAULT_TEAM_LABELS[1], 'userId' => null, 'name' => '', 'isBot' => false],
                ['slotIndex' => 2, 'team' => 2, 'teamName' => self::DEFAULT_TEAM_LABELS[2], 'userId' => null, 'name' => '', 'isBot' => false],
            ];
        }

        if ($mode === 'pvp_2v2') {
            return [
                ['slotIndex' => 0, 'team' => 0, 'teamName' => self::DEFAULT_TEAM_LABELS[0], 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
                ['slotIndex' => 1, 'team' => 1, 'teamName' => self::DEFAULT_TEAM_LABELS[1], 'userId' => null, 'name' => '', 'isBot' => false],
                ['slotIndex' => 2, 'team' => 0, 'teamName' => self::DEFAULT_TEAM_LABELS[0], 'userId' => null, 'name' => '', 'isBot' => false],
                ['slotIndex' => 3, 'team' => 1, 'teamName' => self::DEFAULT_TEAM_LABELS[1], 'userId' => null, 'name' => '', 'isBot' => false],
            ];
        }

        return [
            ['slotIndex' => 0, 'team' => 0, 'teamName' => self::DEFAULT_TEAM_LABELS[0], 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
            ['slotIndex' => 1, 'team' => 1, 'teamName' => self::DEFAULT_TEAM_LABELS[1], 'userId' => null, 'name' => '', 'isBot' => false],
            ['slotIndex' => 2, 'team' => 2, 'teamName' => self::DEFAULT_TEAM_LABELS[2], 'userId' => null, 'name' => '', 'isBot' => false],
            ['slotIndex' => 3, 'team' => 3, 'teamName' => self::DEFAULT_TEAM_LABELS[3], 'userId' => null, 'name' => '', 'isBot' => false],
        ];
    }

    private function resolveFallbackWinnerTeam(array $slots, int $resigningTeam): int
    {
        foreach ($slots as $seat) {
            if ((int) $seat['team'] !== $resigningTeam) {
                return (int) $seat['team'];
            }
        }

        return 0;
    }

    private function computeSeedWind(int $seed, int $turnNumber): float
    {
        $mixed = (($seed ^ ($turnNumber * 2654435761)) & 0x7FFFFFFF);
        $normalized = (($mixed % 2001) - 1000) / 1000;

        return round($normalized, 3);
    }

    private function hasOpenSeat(array $slots): bool
    {
        foreach ($slots as $seat) {
            if (!$seat['isBot'] && $seat['userId'] === null) {
                return true;
            }
        }

        return false;
    }

    private function findSeatByUserId(array $slots, int $userId): ?array
    {
        foreach ($slots as $seat) {
            if (!$seat['isBot'] && (int) ($seat['userId'] ?? -1) === $userId) {
                return $seat;
            }
        }

        return null;
    }

    private function findSeatByIndex(array $slots, int $slotIndex): ?array
    {
        foreach ($slots as $seat) {
            if ((int) $seat['slotIndex'] === $slotIndex) {
                return $seat;
            }
        }

        return null;
    }

    private function canClaimTimeout(
        Connection $connection,
        array $match,
        array $slots,
        array $state,
        int $userId,
        int $myTeam,
    ): bool {
        if ($match['status'] !== 'active') {
            return false;
        }
        $activeSeat = $this->findSeatByIndex($slots, (int) $state['activeSlot']);
        if ($activeSeat === null) {
            return false;
        }
        $isHost = (int) $match['host_id'] === $userId;
        if ($activeSeat['isBot']) {
            if ($isHost) {
                return false;
            }
        } elseif ((int) $activeSeat['team'] === $myTeam) {
            return false;
        }

        return (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM rest_hate_match WHERE code = ? AND updated_at <= CURRENT_TIMESTAMP - INTERVAL '2 minutes'",
            [(string) $match['code']],
        ) > 0;
    }

    private function updateRankedRatings(Connection $connection, array $slots, int $winnerTeam): ?array
    {
        $teamUsers = [0 => [], 1 => []];
        foreach ($slots as $seat) {
            if ($seat['isBot'] || $seat['userId'] === null) {
                return null;
            }
            $teamIndex = (int) $seat['team'];
            if ($teamIndex !== 0 && $teamIndex !== 1) {
                return null;
            }
            $teamUsers[$teamIndex][] = (int) $seat['userId'];
        }

        if ($teamUsers[0] === [] || $teamUsers[1] === []) {
            return null;
        }

        $orderedUserIds = array_values(array_unique([...$teamUsers[0], ...$teamUsers[1]]));
        sort($orderedUserIds, SORT_NUMERIC);

        $ratings = [];
        foreach ($orderedUserIds as $ratedUserId) {
            $connection->executeStatement(
                'INSERT INTO rest_game_score (user_id, game, score, updated_at)
                VALUES (?, ?, ?, CURRENT_TIMESTAMP)
                ON CONFLICT (user_id, game) DO NOTHING',
                [$ratedUserId, self::GAME_KEY, self::INITIAL_RATING],
            );
            $ratings[$ratedUserId] = (int) $connection->fetchOne(
                'SELECT score FROM rest_game_score WHERE user_id = ? AND game = ? FOR UPDATE',
                [$ratedUserId, self::GAME_KEY],
            );
        }

        $team0Average = array_sum(array_map(static fn (int $uid): int => $ratings[$uid], $teamUsers[0])) / count($teamUsers[0]);
        $team1Average = array_sum(array_map(static fn (int $uid): int => $ratings[$uid], $teamUsers[1])) / count($teamUsers[1]);
        $expectedTeam0 = 1 / (1 + 10 ** (($team1Average - $team0Average) / 400));
        $actualTeam0Score = $winnerTeam === -1 ? 0.5 : ($winnerTeam === 0 ? 1.0 : 0.0);
        $delta = (int) round(32 * ($actualTeam0Score - $expectedTeam0));

        foreach ($teamUsers[0] as $uid) {
            $connection->executeStatement(
                'UPDATE rest_game_score SET score = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND game = ?',
                [$ratings[$uid] + $delta, $uid, self::GAME_KEY],
            );
        }
        foreach ($teamUsers[1] as $uid) {
            $connection->executeStatement(
                'UPDATE rest_game_score SET score = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND game = ?',
                [$ratings[$uid] - $delta, $uid, self::GAME_KEY],
            );
        }

        return [0 => $delta, 1 => -$delta];
    }

    private function reply(array|false $match, User $user): JsonResponse
    {
        if ($match === false) {
            return $this->json(['match' => null], headers: ['Cache-Control' => 'no-store']);
        }

        $slots = $this->decodeJson($match['slots']);
        $state = $this->decodeJson($match['state']);
        $userId = $this->requireUserId($user);
        $mySeat = $this->findSeatByUserId($slots, $userId);
        if ($mySeat === null) {
            return $this->json(['match' => null], headers: ['Cache-Control' => 'no-store']);
        }
        $mySlot = (int) $mySeat['slotIndex'];
        $myTeam = (int) $mySeat['team'];

        $normalizedSeats = array_map(
            static fn (array $seat): array => [
                'slotIndex' => (int) $seat['slotIndex'],
                'team' => (int) $seat['team'],
                'teamName' => (string) ($seat['teamName'] ?? ''),
                'userId' => $seat['userId'] === null ? null : (int) $seat['userId'],
                'name' => (string) $seat['name'],
                'isBot' => (bool) $seat['isBot'],
            ],
            array_values($slots),
        );

        $ratingDelta = null;
        if ($myTeam !== null && is_array($state['ratingDelta'] ?? null) && array_key_exists($myTeam, $state['ratingDelta'])) {
            $ratingDelta = (int) $state['ratingDelta'][$myTeam];
        }

        $canClaimTimeout = $this->canClaimTimeout(
            $this->entityManager->getConnection(),
            $match,
            $slots,
            $state,
            $userId,
            $myTeam,
        );

        $lobbyValue = (string) ($state['lobby'] ?? self::LOBBY_PUBLIC);
        if (!in_array($lobbyValue, [self::LOBBY_PUBLIC, self::LOBBY_PRIVATE, self::LOBBY_QUEUE], true)) {
            $lobbyValue = self::LOBBY_PUBLIC;
        }

        return $this->json(
            [
                'match' => [
                    'code' => (string) $match['code'],
                    'lobby' => $lobbyValue,
                    'mode' => (string) $match['mode'],
                    'mapId' => (string) $match['map_id'],
                    'schemeId' => (string) $match['scheme_id'],
                    'status' => (string) $match['status'],
                    'seed' => (int) $match['seed'],
                    'version' => (int) $match['version'],
                    'mySlot' => $mySlot,
                    'myTeam' => $myTeam,
                    'seats' => $normalizedSeats,
                    'activeSlot' => (int) $state['activeSlot'],
                    'roundNumber' => (int) $state['roundNumber'],
                    'turnNumber' => (int) ($state['turnNumber'] ?? 1),
                    'wind' => (float) ($state['wind'] ?? 0.0),
                    'waterRise' => (int) ($state['waterRise'] ?? 0),
                    'terrainOps' => array_values($state['terrainOps'] ?? []),
                    'snapshot' => $state['snapshot'] ?? null,
                    'lastAction' => $state['lastAction'] ?? null,
                    'winnerTeam' => $state['winnerTeam'] === null ? null : (int) $state['winnerTeam'],
                    'reason' => $state['reason'] === null ? null : (string) $state['reason'],
                    'ratingDelta' => $ratingDelta,
                    'canClaimTimeout' => $canClaimTimeout,
                    'hostUserId' => (int) $match['host_id'],
                ],
            ],
            headers: ['Cache-Control' => 'no-store'],
        );
    }

    private function requireUserId(User $user): int
    {
        $userId = $user->getId();
        if ($userId === null) {
            throw $this->createAccessDeniedException();
        }

        return $userId;
    }

    private function formatUserName(User $user): string
    {
        $fullName = trim(($user->getLastname() ?? '') . ' ' . ($user->getFirstname() ?? ''));
        if ($fullName !== '') {
            return $fullName;
        }

        return $user->getLogin() ?? (string) $this->requireUserId($user);
    }

    private function userSeatFilter(int $userId): string
    {
        return $this->encodeJson([['userId' => $userId]]);
    }

    private function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        return json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private function encodeJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function publishMatchUpdate(
        string $code,
        string $status,
        int $version,
        string $type,
        array $extra,
    ): void {
        if ($this->mercureHub === null || $code === '') {
            return;
        }

        try {
            $payload = array_merge(
                [
                    'code' => $code,
                    'status' => $status,
                    'version' => $version,
                    'type' => $type,
                ],
                $extra,
            );
            $this->mercureHub->publish(new Update(
                'hate/match/' . $code,
                $this->encodeJson($payload),
            ));
        } catch (\Throwable) {
        }
    }
}
