<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Rest;

final class LongNarde
{
    public static function start(?int $first = null): array
    {
        $points = array_fill(0, 24, 0);
        $points[0] = 15;
        $points[12] = -15;

        return [
            'points' => $points,
            'off' => [0, 0],
            'turn' => $first ?? random_int(0, 1),
            'dice' => [],
            'rolled' => [],
            'headUsed' => 0,
            'headLimit' => 1,
            'first' => [true, true],
            'winner' => null,
            'reason' => null,
            'pointsWon' => null,
            'lastMoves' => [],
            'botRolled' => [],
            'botMoves' => [],
        ];
    }

    public static function roll(array $state, ?array $dice = null): array
    {
        $dice ??= [random_int(1, 6), random_int(1, 6)];
        $isDouble = $dice[0] === $dice[1];
        $state['rolled'] = $dice;
        $state['dice'] = $isDouble ? array_fill(0, 4, $dice[0]) : $dice;
        $state['headLimit'] = $state['first'][$state['turn']] && $isDouble && in_array($dice[0], [3, 4, 6], true) ? 2 : 1;
        $state['lastMoves'] = [];

        return self::advanceIfBlocked($state);
    }

    public static function legalMoves(array $state): array
    {
        $memoCache = [];
        $bestSequenceLength = 0;
        $bestSingleDie = 0;
        $validMoves = [];
        foreach (self::candidates($state) as $candidateMove) {
            $sequenceLength = 1 + self::maxDice(self::apply($state, $candidateMove), $memoCache);
            $singleDieTiebreak = $sequenceLength === 1 ? $candidateMove['die'] : 0;
            if ([$sequenceLength, $singleDieTiebreak] > [$bestSequenceLength, $bestSingleDie]) {
                [$bestSequenceLength, $bestSingleDie] = [$sequenceLength, $singleDieTiebreak];
                $validMoves = [];
            }
            if ([$sequenceLength, $singleDieTiebreak] === [$bestSequenceLength, $bestSingleDie]) {
                $validMoves[] = $candidateMove;
            }
        }

        return $validMoves;
    }

    public static function move(array $state, array $selectedMove): array
    {
        $state = self::apply($state, $selectedMove);
        $state['lastMoves'][] = $selectedMove;
        $side = $state['turn'];
        if ($state['off'][$side] === 15) {
            $state['winner'] = $side;
            $state['reason'] = 'borne_off';
            $state['pointsWon'] = $state['off'][1 - $side] === 0 ? 2 : 1;
            $state['dice'] = [];

            return $state;
        }

        return self::advanceIfBlocked($state);
    }

    public static function computerTurn(array $state): array
    {
        if ($state['turn'] !== 1 || $state['winner'] !== null) {
            return $state;
        }

        $state = self::roll($state);
        $botRolled = $state['rolled'];
        $botMoves = [];

        while ($state['turn'] === 1 && $state['winner'] === null) {
            $legalOptions = self::legalMoves($state);
            if ($legalOptions === []) {
                break;
            }
            $bestMove = $legalOptions[0];
            $bestScore = -INF;
            foreach ($legalOptions as $optionMove) {
                $nextState = self::apply($state, $optionMove);
                $optionScore = self::searchBotTurnValue($nextState, 1);
                if ($optionScore > $bestScore) {
                    $bestScore = $optionScore;
                    $bestMove = $optionMove;
                }
            }
            $botMoves[] = $bestMove;
            $state = self::move($state, $bestMove);
        }

        $state['botRolled'] = $botRolled;
        $state['botMoves'] = $botMoves;

        return $state;
    }

    private static function searchBotTurnValue(array $state, int $depthRemaining): float
    {
        if ($state['off'][1] === 15) {
            return 10000.0;
        }
        if ($depthRemaining <= 0 || $state['dice'] === []) {
            return self::evaluate($state);
        }

        $candidates = self::candidates($state);
        if ($candidates === []) {
            return self::evaluate($state);
        }

        $bestValue = -INF;
        foreach ($candidates as $nextMove) {
            $value = self::searchBotTurnValue(self::apply($state, $nextMove), $depthRemaining - 1);
            if ($value > $bestValue) {
                $bestValue = $value;
            }
        }

        return $bestValue;
    }

    private static function evaluate(array $state): float
    {
        $score = 34.0 * $state['off'][1];
        $consecutiveRun = 0;
        $lowestOccupiedProgress = 24;

        for ($progress = 0; $progress < 24; ++$progress) {
            $boardIndex = ($progress + 12) % 24;
            $botCount = -$state['points'][$boardIndex];
            if ($botCount > 0 && $progress < $lowestOccupiedProgress) {
                $lowestOccupiedProgress = $progress;
            }
            $consecutiveRun = $botCount > 0 ? $consecutiveRun + 1 : 0;
            if ($botCount > 0) {
                $score += $botCount * $progress * 1.05;
                $score += min(5, $consecutiveRun) * ($progress < 18 ? 2.4 : 0.7);
                $score -= max(0, $botCount - 3) * ($progress === 0 ? 2.4 : ($progress >= 22 ? 1.4 : 0.65));

                for ($lookback = 1; $lookback <= 6; ++$lookback) {
                    $behindBoardIndex = ($boardIndex - $lookback + 24) % 24;
                    $humanBehindCount = $state['points'][$behindBoardIndex];
                    if ($humanBehindCount > 0 && $behindBoardIndex < 12) {
                        $score += min(3, $humanBehindCount) * 0.45;
                    }
                }
            }
        }

        if ($lowestOccupiedProgress >= 18) {
            $score += 14.0;
        }

        return $score;
    }

    private static function advanceIfBlocked(array $state): array
    {
        if (self::candidates($state) === []) {
            $state['first'][$state['turn']] = false;
            $state['turn'] = 1 - $state['turn'];
            $state['dice'] = [];
            $state['headUsed'] = 0;
        }

        return $state;
    }

    private static function maxDice(array $state, array &$memoCache): int
    {
        if ($state['dice'] === []) {
            return 0;
        }

        $remainingDice = $state['dice'];
        sort($remainingDice, SORT_NUMERIC);
        $cacheKey = implode(',', $state['points']) . '|' . $state['headUsed'] . '|' . implode(',', $remainingDice);
        if (isset($memoCache[$cacheKey])) {
            return $memoCache[$cacheKey];
        }

        $bestCount = 0;
        $diceLimit = count($state['dice']);
        foreach (self::candidates($state) as $candidateMove) {
            $bestCount = max($bestCount, 1 + self::maxDice(self::apply($state, $candidateMove), $memoCache));
            if ($bestCount === $diceLimit) {
                break;
            }
        }

        $memoCache[$cacheKey] = $bestCount;

        return $bestCount;
    }

    private static function candidates(array $state): array
    {
        if ($state['dice'] === []) {
            return [];
        }

        $side = $state['turn'];
        $head = $side * 12;
        $sign = 1 - 2 * $side;
        $points = $state['points'];
        $occupiedOwnProgress = [];
        for ($progress = 0; $progress < 24; ++$progress) {
            if ($sign * $points[($head + $progress) % 24] > 0) {
                $occupiedOwnProgress[] = $progress;
            }
        }

        $candidateMoves = [];
        foreach (array_unique($state['dice']) as $dieValue) {
            foreach ($occupiedOwnProgress as $progress) {
                if ($progress === 0 && $state['headUsed'] >= $state['headLimit']) {
                    continue;
                }
                $fromPoint = ($head + $progress) % 24;
                $destinationProgress = $progress + $dieValue;
                if ($destinationProgress >= 24) {
                    if ($occupiedOwnProgress[0] >= 18 && ($destinationProgress === 24 || $progress === $occupiedOwnProgress[0])) {
                        $candidateMoves[] = ['from' => $fromPoint, 'to' => -1, 'die' => $dieValue];
                    }
                    continue;
                }
                $toPoint = ($head + $destinationProgress) % 24;
                if ($sign * $points[$toPoint] < 0) {
                    continue;
                }
                if ($points[$toPoint] === 0 && self::trapsAll($state, $fromPoint, $toPoint, $sign)) {
                    continue;
                }
                $candidateMoves[] = ['from' => $fromPoint, 'to' => $toPoint, 'die' => $dieValue];
            }
        }

        return $candidateMoves;
    }

    private static function trapsAll(array $state, int $fromPoint, int $toPoint, int $sign): bool
    {
        $opponent = 1 - $state['turn'];
        if ($state['off'][$opponent] > 0) {
            return false;
        }

        $points = $state['points'];
        $points[$fromPoint] -= $sign;
        $points[$toPoint] += $sign;
        $consecutiveOwnPoints = 0;
        for ($progress = 23; $progress >= 0; --$progress) {
            $pointCheckers = $sign * $points[($opponent * 12 + $progress) % 24];
            if ($pointCheckers < 0) {
                return false;
            }
            $consecutiveOwnPoints = $pointCheckers > 0 ? $consecutiveOwnPoints + 1 : 0;
            if ($consecutiveOwnPoints === 6) {
                return true;
            }
        }

        return false;
    }

    private static function apply(array $state, array $selectedMove): array
    {
        $side = $state['turn'];
        $sign = 1 - 2 * $side;
        $state['points'][$selectedMove['from']] -= $sign;
        if ($selectedMove['to'] === -1) {
            ++$state['off'][$side];
        } else {
            $state['points'][$selectedMove['to']] += $sign;
        }
        if ($selectedMove['from'] === $side * 12) {
            ++$state['headUsed'];
        }
        $dieIndex = array_search($selectedMove['die'], $state['dice'], true);
        if ($dieIndex !== false) {
            array_splice($state['dice'], (int) $dieIndex, 1);
        }

        return $state;
    }
}
