<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Rest;

use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/rest/leaderboard')]
final class RestLeaderboardController extends AbstractController
{
    private const TOP_LIMIT = 10;
    private const DEFAULT_GAME = 'zuma';
    private const MAX_SCORE = 2147483647;

    private const SERVER_RATED_GAMES = [
        'backgammon',
        'hate',
    ];

    private const HIGH_SCORE_GAMES = [
        'tetris',
        'block-blast',
        'singularity',
        'kopatel',
        'bastion',
        'zuma',
    ];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[Route('', name: 'spa_api_rest_leaderboard_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $resolvedGame = $this->resolveGame($request->query->getString('game'));
        if ($resolvedGame === null) {
            return $this->json(['error' => 'invalid_game'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(
            [
                'items' => $this->readTopScores($resolvedGame),
                'personal' => $this->readPersonalScore($user, $resolvedGame),
            ],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    #[Route('', name: 'spa_api_rest_leaderboard_submit', methods: ['POST'])]
    public function submit(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $requestPayload = $request->toArray();
        $rawGame = isset($requestPayload['game']) && is_string($requestPayload['game'])
            ? $requestPayload['game']
            : '';
        $resolvedGame = $this->resolveGame($rawGame);
        if ($resolvedGame === null) {
            return $this->json(['error' => 'invalid_game'], Response::HTTP_BAD_REQUEST);
        }

        if (in_array($resolvedGame, self::SERVER_RATED_GAMES, true)) {
            return $this->json(['error' => 'rating_calculated_by_server'], Response::HTTP_BAD_REQUEST);
        }

        $submittedScore = $requestPayload['score'] ?? null;
        if (!is_int($submittedScore) || $submittedScore < 0 || $submittedScore > self::MAX_SCORE) {
            return $this->json(['error' => 'invalid_score'], Response::HTTP_BAD_REQUEST);
        }

        $userId = $user->getId();
        if ($userId === null) {
            return $this->json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $isNewRecord = false;
        if ($submittedScore > 0) {
            $isNewRecord = $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO rest_game_score (user_id, game, score, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)
                ON CONFLICT (user_id, game) DO UPDATE SET score = EXCLUDED.score, updated_at = EXCLUDED.updated_at
                WHERE rest_game_score.score < EXCLUDED.score',
                [$userId, $resolvedGame, $submittedScore],
            ) > 0;
        }

        return $this->json(
            [
                'items' => $this->readTopScores($resolvedGame),
                'newRecord' => $isNewRecord,
                'personal' => $this->readPersonalScore($user, $resolvedGame),
            ],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    private function readPersonalScore(User $user, string $game): ?int
    {
        $userId = $user->getId();
        if ($userId === null) {
            return null;
        }

        $scoreValue = $this->entityManager->getConnection()->fetchOne(
            'SELECT score FROM rest_game_score WHERE user_id = ? AND game = ?',
            [$userId, $game],
        );

        return $scoreValue === false ? null : (int) $scoreValue;
    }

    private function readTopScores(string $game): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT s.score, u.id, u.lastname, u.firstname, u.login
            FROM rest_game_score s
            INNER JOIN "user" u ON u.id = s.user_id
            WHERE s.game = ?
            ORDER BY s.score DESC, s.updated_at ASC
            LIMIT ' . self::TOP_LIMIT,
            [$game],
        );

        return array_map(static function (array $row): array {
            $fullName = trim(((string) ($row['lastname'] ?? '')) . ' ' . ((string) ($row['firstname'] ?? '')));
            $displayName = $fullName !== ''
                ? $fullName
                : ((string) ($row['login'] ?? '') ?: (string) $row['id']);

            return [
                'name' => $displayName,
                'score' => (int) $row['score'],
            ];
        }, $rows);
    }

    private function resolveGame(string $requestedGame): ?string
    {
        $normalized = trim($requestedGame);
        if ($normalized === '') {
            return self::DEFAULT_GAME;
        }
        if ($normalized === 'frog') {
            $normalized = 'zuma';
        }
        if (
            in_array($normalized, self::SERVER_RATED_GAMES, true)
            || in_array($normalized, self::HIGH_SCORE_GAMES, true)
        ) {
            return $normalized;
        }

        return null;
    }
}
