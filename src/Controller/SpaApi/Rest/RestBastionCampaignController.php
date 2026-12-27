<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Rest;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/rest/bastion/campaign/{accountId<\d+>}')]
final class RestBastionCampaignController extends AbstractController
{
    private const LAST_LEVEL = 100;
    private const MAX_STARS = 3;

    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('', name: 'spa_api_rest_bastion_campaign_read', methods: ['GET'])]
    public function read(int $accountId, #[CurrentUser] User $user): JsonResponse
    {
        $this->requireOwnAccount($accountId, $user);
        $row = $this->connection->fetchAssociative(
            'SELECT completed_level, stars FROM rest_bastion_campaign WHERE user_id = ?',
            [$accountId],
        );

        if ($row === false) {
            return $this->progressResponse(0, []);
        }

        return $this->progressResponse((int) $row['completed_level'], $row['stars']);
    }

    #[Route('', name: 'spa_api_rest_bastion_campaign_save', methods: ['PUT'])]
    public function save(int $accountId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->requireOwnAccount($accountId, $user);
        $payload = $request->toArray();

        $completed = $payload['completed'] ?? null;
        if (!is_int($completed) || $completed < 1 || $completed > self::LAST_LEVEL) {
            return $this->json(['error' => 'invalid_campaign_level'], Response::HTTP_BAD_REQUEST);
        }

        $level = $payload['level'] ?? null;
        if ($level !== null && (!is_int($level) || $level < 1 || $level > self::LAST_LEVEL)) {
            return $this->json(['error' => 'invalid_campaign_level'], Response::HTTP_BAD_REQUEST);
        }

        $stars = $payload['stars'] ?? null;
        if ($stars !== null && (!is_int($stars) || $stars < 1 || $stars > self::MAX_STARS)) {
            return $this->json(['error' => 'invalid_campaign_stars'], Response::HTTP_BAD_REQUEST);
        }

        if ($stars === null) {
            $saved = $this->connection->fetchAssociative(
                "INSERT INTO rest_bastion_campaign (user_id, completed_level, stars, updated_at)
                VALUES (?, ?, '{}'::jsonb, CURRENT_TIMESTAMP)
                ON CONFLICT (user_id) DO UPDATE SET
                    completed_level = GREATEST(rest_bastion_campaign.completed_level, EXCLUDED.completed_level),
                    updated_at = CURRENT_TIMESTAMP
                RETURNING completed_level, stars",
                [$accountId, $completed],
            );
        } else {
            $starLevelKey = (string) ($level ?? $completed);
            $saved = $this->connection->fetchAssociative(
                'INSERT INTO rest_bastion_campaign (user_id, completed_level, stars, updated_at)
                VALUES (?, ?, jsonb_build_object(CAST(? AS TEXT), to_jsonb(CAST(? AS INT))), CURRENT_TIMESTAMP)
                ON CONFLICT (user_id) DO UPDATE SET
                    completed_level = GREATEST(rest_bastion_campaign.completed_level, EXCLUDED.completed_level),
                    stars = jsonb_set(
                        rest_bastion_campaign.stars,
                        ARRAY[CAST(? AS TEXT)],
                        to_jsonb(GREATEST(COALESCE((rest_bastion_campaign.stars ->> CAST(? AS TEXT))::int, 0), CAST(? AS INT))),
                        true
                    ),
                    updated_at = CURRENT_TIMESTAMP
                RETURNING completed_level, stars',
                [$accountId, $completed, $starLevelKey, $stars, $starLevelKey, $starLevelKey, $stars],
            );
        }

        return $this->progressResponse((int) $saved['completed_level'], $saved['stars']);
    }

    private function requireOwnAccount(int $accountId, User $user): void
    {
        if ($user->getId() !== $accountId) {
            throw $this->createAccessDeniedException();
        }
    }

    private function progressResponse(int $completed, mixed $rawStars): JsonResponse
    {
        $decodedStars = is_string($rawStars)
            ? json_decode($rawStars, true, 512, JSON_THROW_ON_ERROR)
            : $rawStars;

        $normalizedStars = [];
        if (is_array($decodedStars)) {
            foreach ($decodedStars as $levelKey => $starValue) {
                $normalizedStars[(string) $levelKey] = (int) $starValue;
            }
        }

        return $this->json(
            ['completed' => $completed, 'stars' => (object) $normalizedStars],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
