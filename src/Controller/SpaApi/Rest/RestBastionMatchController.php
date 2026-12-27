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

#[Route('/spa/api/rest/bastion/match')]
final class RestBastionMatchController extends AbstractController
{
    private const GAME_KEY = 'bastion';
    private const INITIAL_RATING = 1200;
    private const BOT_NAME = 'Бот-Канонир';
    private const LOBBY_PRIVATE = 'private';
    private const LOBBY_QUEUE = 'queue';
    private const LAST_CAMPAIGN_LEVEL = 100;

    private const MODES = ['pvp_1v1', 'pvp_2v2', 'pve_2v2', 'campaign'];
    private const RANKED_MODES = ['pvp_1v1', 'pvp_2v2'];
    private const TOPOLOGIES = ['two_citadels', 'four_bastions'];
    private const ARRANGEMENTS = ['echelon', 'crossfire'];
    private const BIOMES = [
        'emerald_cliffs',
        'iron_mines',
        'clockwork_valley',
        'alchemist_marsh',
        'cloud_spires',
        'frost_fjord',
        'storm_ridge',
        'mirror_ruins',
        'obsidian_crater',
        'eternal_citadel',
    ];
    private const PHASES = ['aim', 'build', 'finished'];
    private const COMMAND_KINDS = ['shot', 'support_drone', 'build_commit'];

    private const WAITING_CONDITION = "status = 'waiting' AND updated_at > CURRENT_TIMESTAMP -
        CASE WHEN state->>'lobby' = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?HubInterface $mercureHub = null,
    ) {
    }

    #[Route('', name: 'spa_api_rest_bastion_match_state', methods: ['GET'])]
    public function state(#[CurrentUser] User $user): JsonResponse
    {
        $connection = $this->entityManager->getConnection();
        $userId = $this->requireUserId($user);
        $match = $this->findCurrentMatch($connection, $userId);

        if ($match === false) {
            $match = $connection->fetchAssociative(
                "SELECT * FROM rest_bastion_match
                WHERE slots @> CAST(? AS jsonb) AND status = 'finished'
                ORDER BY updated_at DESC, code DESC LIMIT 1",
                [$this->userSeatFilter($userId)],
            );
        } elseif ($match['status'] === 'waiting') {
            $state = $this->decodeJson($match['state']);
            if (($state['lobby'] ?? null) === self::LOBBY_QUEUE) {
                $connection->executeStatement(
                    "UPDATE rest_bastion_match SET updated_at = CURRENT_TIMESTAMP
                    WHERE code = ? AND status = 'waiting'
                    AND updated_at BETWEEN CURRENT_TIMESTAMP - INTERVAL '90 seconds' AND CURRENT_TIMESTAMP - INTERVAL '15 seconds'",
                    [$match['code']],
                );
            }
        }

        return $this->reply($match, $user);
    }

    #[Route('', name: 'spa_api_rest_bastion_match_action', methods: ['POST'])]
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

        try {
            $match = $this->entityManager->getConnection()->transactional(
                fn (Connection $connection): array|false => match ($action) {
                    'create', 'queue', 'join' => $this->enterMatch($connection, $userId, $playerName, $action, $code, $payload),
                    'add_bot', 'start', 'cancel', 'command', 'resign', 'timeout' => $this->updateMatch($connection, $userId, $action, $code, $payload),
                    default => throw new ConflictHttpException('invalid_action'),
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
            );
        } elseif ($code !== '') {
            $this->publishMatchUpdate($code, 'cancelled', 0);
        }

        return $this->reply($match, $user);
    }

    private function findCurrentMatch(Connection $connection, int $userId): array|false
    {
        return $connection->fetchAssociative(
            "SELECT * FROM rest_bastion_match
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
            $config = $this->parseCreateConfig($payload);
        }

        $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtext('pulse_rest_bastion_lobby'))");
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
            "DELETE FROM rest_bastion_match
            WHERE status = 'waiting'
            AND updated_at <= CURRENT_TIMESTAMP -
                CASE WHEN state->>'lobby' = 'queue' THEN INTERVAL '90 seconds' ELSE INTERVAL '30 minutes' END",
        );

        $existingRoom = false;
        if ($action === 'join') {
            $existingRoom = $connection->fetchAssociative(
                "SELECT * FROM rest_bastion_match
                WHERE code = ?
                AND state->>'lobby' = 'private'
                AND " . self::WAITING_CONDITION . "
                AND slots @> '[{" . '"userId":null,"isBot":false' . "}]'::jsonb
                FOR UPDATE",
                [$code],
            );
            if ($existingRoom === false) {
                throw new NotFoundHttpException('room_unavailable');
            }
        } elseif ($action === 'queue') {
            $existingRoom = $connection->fetchAssociative(
                "SELECT * FROM rest_bastion_match
                WHERE mode = ?
                AND topology = ?
                AND campaign_level IS NOT DISTINCT FROM CAST(? AS SMALLINT)
                AND state->>'lobby' = 'queue'
                AND " . self::WAITING_CONDITION . "
                AND slots @> '[{" . '"userId":null,"isBot":false' . "}]'::jsonb
                ORDER BY updated_at ASC, code ASC LIMIT 1 FOR UPDATE",
                [$config['mode'], $config['topology'], $config['campaignLevel']],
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

            $nextStatus = $this->hasOpenSeat($slots) ? 'waiting' : 'active';

            return $connection->fetchAssociative(
                'UPDATE rest_bastion_match
                SET slots = CAST(? AS jsonb), status = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
                WHERE code = ? RETURNING *',
                [$this->encodeJson($slots), $nextStatus, $existingRoom['code']],
            );
        }

        $lobbyType = $action === 'queue' ? self::LOBBY_QUEUE : self::LOBBY_PRIVATE;
        $slots = $this->buildInitialSlots($config['mode'], $userId, $playerName);
        $state = [
            'lobby' => $lobbyType,
            'activeSlot' => 0,
            'phase' => 'aim',
            'roundNumber' => 1,
            'commands' => [],
            'winnerTeam' => null,
            'reason' => null,
            'ratingDelta' => null,
        ];
        $seed = random_int(1, 2147483647);

        do {
            $createdMatch = $connection->fetchAssociative(
                "INSERT INTO rest_bastion_match (
                    code, host_id, mode, topology, arrangement, biome_id, campaign_level,
                    status, seed, slots, state, version, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, 'waiting', ?, CAST(? AS jsonb), CAST(? AS jsonb), 1, CURRENT_TIMESTAMP
                ) ON CONFLICT (code) DO NOTHING RETURNING *",
                [
                    strtoupper(bin2hex(random_bytes(4))),
                    $userId,
                    $config['mode'],
                    $config['topology'],
                    $config['arrangement'],
                    $config['biomeId'],
                    $config['campaignLevel'],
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
    ): array|false {
        if ($code === '') {
            throw new BadRequestHttpException('invalid_code');
        }

        $match = $connection->fetchAssociative(
            'SELECT * FROM rest_bastion_match WHERE code = ? AND slots @> CAST(? AS jsonb) FOR UPDATE',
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
        $isHost = (int) $match['host_id'] === $userId;

        if ($action === 'cancel') {
            if ($match['status'] !== 'waiting') {
                throw new ConflictHttpException('match_changed');
            }
            if ($isHost) {
                $connection->delete('rest_bastion_match', ['code' => $code]);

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
                'UPDATE rest_bastion_match SET slots = CAST(? AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE code = ?',
                [$this->encodeJson($slots), $code],
            );

            return false;
        }

        if ($action === 'add_bot' || $action === 'start') {
            if ($match['status'] !== 'waiting') {
                throw new ConflictHttpException('match_changed');
            }
            if (!$isHost) {
                throw new AccessDeniedHttpException('host_only');
            }

            $state = $this->decodeJson($match['state']);
            $didAssignBot = false;

            if ($action === 'add_bot') {
                foreach ($slots as &$seat) {
                    if (!$seat['isBot'] && $seat['userId'] === null) {
                        $seat['isBot'] = true;
                        $seat['userId'] = null;
                        $seat['name'] = $this->formatBotSeatName((int) $seat['slotIndex']);
                        $didAssignBot = true;
                        break;
                    }
                }
                unset($seat);
                if (!$didAssignBot) {
                    throw new ConflictHttpException('no_open_seat');
                }
                $nextStatus = 'waiting';
            } else {
                foreach ($slots as &$seat) {
                    if (!$seat['isBot'] && $seat['userId'] === null) {
                        $seat['isBot'] = true;
                        $seat['userId'] = null;
                        $seat['name'] = $this->formatBotSeatName((int) $seat['slotIndex']);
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
                'UPDATE rest_bastion_match
                SET slots = CAST(? AS jsonb), state = CAST(? AS jsonb), status = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP
                WHERE code = ? RETURNING *',
                [$this->encodeJson($slots), $this->encodeJson($state), $nextStatus, $code],
            );
        }

        if ($match['status'] !== 'active') {
            throw new ConflictHttpException('match_changed');
        }

        $state = $this->decodeJson($match['state']);
        $mySeat = $this->findSeatByUserId($slots, $userId);
        if ($mySeat === null) {
            throw new NotFoundHttpException('room_unavailable');
        }
        $mySlot = (int) $mySeat['slotIndex'];
        $myTeam = (int) $mySeat['team'];

        if ($action === 'resign' || $action === 'timeout') {
            if ($action === 'timeout' && !$this->canClaimTimeout($connection, $match, $slots, $state, $mySlot, $myTeam)) {
                throw new ConflictHttpException('timeout_unavailable');
            }
            $winnerTeam = $action === 'resign' ? 1 - $myTeam : $myTeam;
            $state['winnerTeam'] = $winnerTeam;
            $state['reason'] = $action === 'resign' ? 'resigned' : 'timeout';
            $state['phase'] = 'finished';
        } elseif ($action === 'command') {
            $state = $this->applyTurnCommand($slots, $state, $mySlot, $isHost, $payload);
        } else {
            throw new ConflictHttpException('invalid_action');
        }

        $nextStatus = $state['winnerTeam'] === null ? 'active' : 'finished';
        if ($state['winnerTeam'] !== null && ($state['lobby'] ?? null) === self::LOBBY_QUEUE && in_array($match['mode'], self::RANKED_MODES, true)) {
            $ratingDelta = $this->updateRankedRatings($connection, $slots, (int) $state['winnerTeam']);
            if ($ratingDelta !== null) {
                $state['ratingDelta'] = $ratingDelta;
            }
        }

        return $connection->fetchAssociative(
            'UPDATE rest_bastion_match
            SET status = ?, state = CAST(? AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP
            WHERE code = ? RETURNING *',
            [$nextStatus, $this->encodeJson($state), $code],
        );
    }

    private function applyTurnCommand(
        array $slots,
        array $state,
        int $mySlot,
        bool $isHost,
        array $payload,
    ): array {
        $command = $payload['command'] ?? null;
        if (!is_array($command) || array_is_list($command)) {
            throw new BadRequestHttpException('invalid_command');
        }

        $kind = $command['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::COMMAND_KINDS, true)) {
            throw new BadRequestHttpException('invalid_command');
        }

        $actorSlot = $command['actorSlot'] ?? null;
        $seatCount = count($slots);
        if (!is_int($actorSlot) || $actorSlot < 0 || $actorSlot >= $seatCount) {
            throw new BadRequestHttpException('invalid_command');
        }

        if ($kind === 'shot') {
            $hasValidWeapon = is_string($command['weaponId'] ?? null) && $command['weaponId'] !== '';
            $hasValidTurret = is_string($command['turretId'] ?? null) && $command['turretId'] !== '';
            $hasValidAngle = isset($command['angleDeg']) && (is_int($command['angleDeg']) || is_float($command['angleDeg']));
            $hasValidPower = isset($command['power']) && (is_int($command['power']) || is_float($command['power']));
            if (!$hasValidWeapon || !$hasValidTurret || !$hasValidAngle || !$hasValidPower) {
                throw new BadRequestHttpException('invalid_command');
            }
        } elseif ($kind === 'support_drone') {
            $hasValidFortress = is_int($command['targetFortressId'] ?? null);
            $hasValidMode = in_array($command['mode'] ?? null, ['repair', 'scout'], true);
            if (!$hasValidFortress || !$hasValidMode) {
                throw new BadRequestHttpException('invalid_command');
            }
        } elseif ($kind === 'build_commit') {
            if (!isset($command['placements']) || !is_array($command['placements']) || !array_is_list($command['placements'])) {
                throw new BadRequestHttpException('invalid_command');
            }
        }

        $nextActiveSlot = $payload['nextActiveSlot'] ?? null;
        $nextPhase = $payload['nextPhase'] ?? null;
        $nextRoundNumber = $payload['nextRoundNumber'] ?? null;
        $winnerTeam = $payload['winnerTeam'] ?? null;

        if (!is_int($nextActiveSlot) || $nextActiveSlot < 0 || $nextActiveSlot >= $seatCount) {
            throw new BadRequestHttpException('invalid_command');
        }
        if (!is_string($nextPhase) || !in_array($nextPhase, self::PHASES, true)) {
            throw new BadRequestHttpException('invalid_command');
        }
        if (!is_int($nextRoundNumber) || $nextRoundNumber < (int) $state['roundNumber']) {
            throw new BadRequestHttpException('invalid_command');
        }
        if ($winnerTeam !== null && $winnerTeam !== 0 && $winnerTeam !== 1) {
            throw new BadRequestHttpException('invalid_command');
        }
        if ($nextPhase === 'finished' && $winnerTeam === null) {
            throw new BadRequestHttpException('invalid_command');
        }

        $activeSlot = (int) $state['activeSlot'];
        $activeSeat = $this->findSeatByIndex($slots, $activeSlot);
        $actorSeat = $this->findSeatByIndex($slots, $actorSlot);
        $currentPhase = (string) $state['phase'];

        if ($currentPhase === 'build') {
            if ($kind !== 'build_commit') {
                throw new BadRequestHttpException('invalid_command');
            }
            $canSubmitBuild = $actorSlot === $mySlot || ($isHost && $actorSeat !== null && $actorSeat['isBot']);
            if (!$canSubmitBuild) {
                throw new ConflictHttpException('not_your_turn');
            }
            if ($this->hasSlotCommittedBuildInCurrentPhase($state['commands'], $actorSlot)) {
                throw new ConflictHttpException('match_changed');
            }
        } else {
            if ($kind === 'build_commit') {
                throw new BadRequestHttpException('invalid_command');
            }
            $isOwnTurn = $activeSlot === $mySlot && $actorSlot === $mySlot;
            $isHostBotTurn = $isHost && $activeSeat !== null && $activeSeat['isBot'] && $actorSlot === $activeSlot;
            if (!$isOwnTurn && !$isHostBotTurn) {
                throw new ConflictHttpException('not_your_turn');
            }
        }

        $state['commands'][] = $command;
        $state['activeSlot'] = $nextActiveSlot;
        $state['roundNumber'] = $nextRoundNumber;

        if ($winnerTeam !== null) {
            $state['phase'] = 'finished';
            $state['winnerTeam'] = $winnerTeam;
            $state['reason'] = 'king_slain';
        } else {
            $state['phase'] = $nextPhase;
        }

        return $state;
    }

    private function parseCreateConfig(array $payload): array
    {
        $mode = $payload['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            throw new BadRequestHttpException('invalid_mode');
        }

        $topology = $payload['topology'] ?? null;
        if (!is_string($topology) || !in_array($topology, self::TOPOLOGIES, true)) {
            throw new BadRequestHttpException('invalid_topology');
        }

        $arrangement = $payload['arrangement'] ?? 'echelon';
        if (!is_string($arrangement) || !in_array($arrangement, self::ARRANGEMENTS, true)) {
            throw new BadRequestHttpException('invalid_arrangement');
        }

        $biomeId = $payload['biomeId'] ?? 'emerald_cliffs';
        if (!is_string($biomeId) || !in_array($biomeId, self::BIOMES, true)) {
            throw new BadRequestHttpException('invalid_biome');
        }

        $campaignLevel = null;
        if ($mode === 'campaign') {
            $rawCampaignLevel = $payload['campaignLevel'] ?? 1;
            if (!is_int($rawCampaignLevel) || $rawCampaignLevel < 1 || $rawCampaignLevel > self::LAST_CAMPAIGN_LEVEL) {
                throw new BadRequestHttpException('invalid_campaign_level');
            }
            $campaignLevel = $rawCampaignLevel;
        }

        if ($mode === 'pvp_1v1') {
            $topology = 'two_citadels';
        }
        if ($topology === 'two_citadels') {
            $arrangement = 'echelon';
        }

        return [
            'mode' => $mode,
            'topology' => $topology,
            'arrangement' => $arrangement,
            'biomeId' => $biomeId,
            'campaignLevel' => $campaignLevel,
        ];
    }

    private function buildInitialSlots(string $mode, int $hostUserId, string $hostName): array
    {
        if ($mode === 'pvp_1v1') {
            return [
                ['slotIndex' => 0, 'team' => 0, 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
                ['slotIndex' => 1, 'team' => 1, 'userId' => null, 'name' => '', 'isBot' => false],
            ];
        }

        if ($mode === 'pvp_2v2') {
            return [
                ['slotIndex' => 0, 'team' => 0, 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
                ['slotIndex' => 1, 'team' => 1, 'userId' => null, 'name' => '', 'isBot' => false],
                ['slotIndex' => 2, 'team' => 0, 'userId' => null, 'name' => '', 'isBot' => false],
                ['slotIndex' => 3, 'team' => 1, 'userId' => null, 'name' => '', 'isBot' => false],
            ];
        }

        return [
            ['slotIndex' => 0, 'team' => 0, 'userId' => $hostUserId, 'name' => $hostName, 'isBot' => false],
            ['slotIndex' => 1, 'team' => 1, 'userId' => null, 'name' => $this->formatBotSeatName(1), 'isBot' => true],
            ['slotIndex' => 2, 'team' => 0, 'userId' => null, 'name' => '', 'isBot' => false],
            ['slotIndex' => 3, 'team' => 1, 'userId' => null, 'name' => $this->formatBotSeatName(3), 'isBot' => true],
        ];
    }

    private function formatBotSeatName(int $slotIndex): string
    {
        return match ($slotIndex) {
            0, 2 => 'Бот-Союзник',
            1 => 'Бот-Канонир I',
            3 => 'Бот-Канонир II',
            default => self::BOT_NAME,
        };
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

    private function hasHumanOnTeam(array $slots, int $team): bool
    {
        foreach ($slots as $seat) {
            if ((int) $seat['team'] === $team && !$seat['isBot'] && $seat['userId'] !== null) {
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
        int $mySlot,
        int $myTeam,
    ): bool {
        if ($match['status'] !== 'active') {
            return false;
        }
        if (!$this->hasHumanOnTeam($slots, 1 - $myTeam)) {
            return false;
        }

        if ($state['phase'] === 'build') {
            if (!$this->hasSlotCommittedBuildInCurrentPhase($state['commands'], $mySlot)) {
                return false;
            }
            if (!$this->hasUncommittedHumanOnTeam($slots, $state['commands'], 1 - $myTeam)) {
                return false;
            }
        } else {
            $activeSeat = $this->findSeatByIndex($slots, (int) $state['activeSlot']);
            if ($activeSeat === null || $activeSeat['isBot'] || (int) $activeSeat['team'] === $myTeam) {
                return false;
            }
        }

        return $this->isTimeoutElapsed($connection, (string) $match['code']);
    }

    private function hasSlotCommittedBuildInCurrentPhase(array $commands, int $slotIndex): bool
    {
        for ($index = count($commands) - 1; $index >= 0; --$index) {
            $command = $commands[$index];
            if (($command['kind'] ?? null) !== 'build_commit') {
                break;
            }
            if ((int) ($command['actorSlot'] ?? -1) === $slotIndex) {
                return true;
            }
        }

        return false;
    }

    private function hasUncommittedHumanOnTeam(array $slots, array $commands, int $team): bool
    {
        foreach ($slots as $seat) {
            if ((int) $seat['team'] !== $team || $seat['isBot'] || $seat['userId'] === null) {
                continue;
            }
            if (!$this->hasSlotCommittedBuildInCurrentPhase($commands, (int) $seat['slotIndex'])) {
                return true;
            }
        }

        return false;
    }

    private function isTimeoutElapsed(Connection $connection, string $code): bool
    {
        return (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM rest_bastion_match WHERE code = ? AND updated_at <= CURRENT_TIMESTAMP - INTERVAL '5 minutes'",
            [$code],
        ) > 0;
    }

    private function updateRankedRatings(Connection $connection, array $slots, int $winnerTeam): ?array
    {
        $teamUsers = [0 => [], 1 => []];
        foreach ($slots as $seat) {
            if ($seat['isBot'] || $seat['userId'] === null) {
                return null;
            }
            $teamUsers[(int) $seat['team']][] = (int) $seat['userId'];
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
        $delta = (int) round(32 * (($winnerTeam === 0 ? 1 : 0) - $expectedTeam0));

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
        $mySlot = $mySeat === null ? null : (int) $mySeat['slotIndex'];
        $myTeam = $mySeat === null ? null : (int) $mySeat['team'];

        $normalizedSeats = array_map(
            static fn (array $seat): array => [
                'slotIndex' => (int) $seat['slotIndex'],
                'team' => (int) $seat['team'],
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

        $canClaimTimeout = $mySlot !== null
            && $myTeam !== null
            && $this->canClaimTimeout($this->entityManager->getConnection(), $match, $slots, $state, $mySlot, $myTeam);

        return $this->json(
            [
                'match' => [
                    'code' => (string) $match['code'],
                    'lobby' => ($state['lobby'] ?? self::LOBBY_PRIVATE) === self::LOBBY_QUEUE
                        ? self::LOBBY_QUEUE
                        : self::LOBBY_PRIVATE,
                    'mode' => (string) $match['mode'],
                    'topology' => (string) $match['topology'],
                    'arrangement' => (string) $match['arrangement'],
                    'biomeId' => (string) $match['biome_id'],
                    'campaignLevel' => $match['campaign_level'] === null ? null : (int) $match['campaign_level'],
                    'status' => (string) $match['status'],
                    'seed' => (int) $match['seed'],
                    'version' => (int) $match['version'],
                    'mySlot' => $mySlot,
                    'myTeam' => $myTeam,
                    'seats' => $normalizedSeats,
                    'activeSlot' => (int) $state['activeSlot'],
                    'phase' => (string) $state['phase'],
                    'roundNumber' => (int) $state['roundNumber'],
                    'commands' => array_values($state['commands']),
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

    private function publishMatchUpdate(string $code, string $status, int $version): void
    {
        if ($this->mercureHub === null || $code === '') {
            return;
        }

        try {
            $this->mercureHub->publish(new Update(
                'bastion/match/' . $code,
                $this->encodeJson([
                    'code' => $code,
                    'status' => $status,
                    'version' => $version,
                ]),
            ));
        } catch (\Throwable) {
        }
    }
}
