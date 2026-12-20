<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MapsHmarkPlayImage;
use App\Http\Controllers\Controller;
use App\Models\DefensivePlay;
use App\Models\Play;
use App\Services\PlayRppScoreCalculator;
use App\Support\ConfiguredPlaySort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class MatchPlaysController extends Controller
{
    use MapsHmarkPlayImage;

    private const EXPECTED_YARD_VALUES = ['short', 'medium', 'long', 'open_down'];

    public function __construct(
        private readonly ConfiguredPlaySort $playSort,
        private readonly PlayRppScoreCalculator $rppCalculator,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $this->validateListRequest($request);
        $sorts = $this->playSort->parseSort($validated['sort'] ?? null);
        $isOffensive = $validated['possession'] === 'offensive';

        if ($isOffensive) {
            $hMarkPosition = $this->resolveHMarkPosition($request);

            $query = $this->offensivePlayQuery((int) $validated['league_id'], (int) $validated['matchId']);

            $this->applyFilters($query, $validated, 'play_name');
            $this->applySorting($query, $sorts, 'plays');

            return $this->respondWithPlays(
                $query,
                $request,
                $sorts,
                true,
                (int) $validated['matchId'],
                fn (Play $play) => $this->mapOffensivePlayImage($play, $hMarkPosition)
            );
        }

        $query = $this->defensivePlayQuery((int) $validated['league_id']);

        $this->applyFilters($query, $validated, 'name');
        $this->applySorting($query, $sorts, 'defensive_plays');

        return $this->respondWithPlays(
            $query,
            $request,
            $sorts,
            false,
            (int) $validated['matchId'],
            fn (DefensivePlay $play) => $play->toArray()
        );
    }

    private function validateListRequest(Request $request): array
    {
        $rules = [
            'league_id' => 'required|integer|exists:leagues,id',
            'matchId' => 'required|integer',
            'possession' => 'required|string|in:offensive,defensive',
            'down' => 'nullable|integer|in:1,2,3,4',
            'distance' => 'nullable|integer|min:1|max:100',
            'expectedyard' => 'nullable|string|in:' . implode(',', self::EXPECTED_YARD_VALUES),
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string',
            'sort' => 'nullable|string|max:500',
            'h_mark_position' => $this->hMarkPositionValidationRule(),
        ];

        return $request->validate($rules);
    }

    private function offensivePlayQuery(int $leagueId, int $matchId): Builder
    {
        return Play::with([
            'roles',
            'playResults',
            'offensiveTargets.offensivePosition',
            'offensiveTargets.defensivePosition',
        ])
            ->whereHas('configuredLeagues', function ($q) use ($leagueId, $matchId) {
                $q->where('configure_plays.league_id', $leagueId)
                    ->where('configure_plays.match_id', $matchId);
            })
            ->withCount($this->playResultCountDefinitions($leagueId))
            ->withAvg($this->yardageDifferenceDefinition($leagueId), 'yardage_difference');
    }

    private function defensivePlayQuery(int $leagueId): Builder
    {
        return DefensivePlay::with('playResults', 'strategyBlitz', 'formation', 'personals.teamPlayer.player')
            ->where('league_id', $leagueId)
            ->withCount($this->playResultCountDefinitions($leagueId))
            ->withAvg($this->yardageDifferenceDefinition($leagueId), 'yardage_difference');
    }

    /**
     * play_results carries no league/team column of its own - it's only reachable
     * to a league via its game_id - so every count here must join through games and
     * filter to the requesting league, or a Global Play's stats bleed in from every
     * other league that has ever used it.
     *
     * @return array<string, callable>
     */
    private function playResultCountDefinitions(int $leagueId): array
    {
        $scoped = function ($q) use ($leagueId) {
            $q->join('games', 'games.id', '=', 'play_results.game_id')
                ->where('games.league_id', $leagueId);
        };

        return [
            'playResults as win_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 0);
            },
            'playResults as win_result_rain' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'rain');
            },
            'playResults as win_result_snow' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'snow');
            },
            'playResults as loss_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'loss')->where('play_results.is_practice', 0);
            },
            'playResults as practice_win_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 1);
            },
            'playResults as practice_loss_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'loss')->where('play_results.is_practice', 1);
            },
            'playResults as total_count' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.is_practice', 0);
            },
            'playResults as total_practice_count' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.is_practice', 1);
            },
            'playResults as total_rain' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.weather', 'rain');
            },
            'playResults as total_snow' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.weather', 'snow');
            },
        ];
    }

    /**
     * @return array<string, callable>
     */
    private function yardageDifferenceDefinition(int $leagueId): array
    {
        return ['playResults as yardage_difference' => function ($q) use ($leagueId) {
            $q->join('games', 'games.id', '=', 'play_results.game_id')
                ->where('games.league_id', $leagueId);
        }];
    }

    private function applySorting(Builder $query, array $sorts, string $table): void
    {
        if ($sorts === []) {
            $this->playSort->applyDefaultSqlSort($query, $table);

            return;
        }

        if (!$this->playSort->requiresTotalScore($sorts)) {
            $this->playSort->applySqlSorts($query, $sorts, $table);
        }
    }

    private function applyFilters(Builder $query, array $validated, string $searchColumn): void
    {
        $down = $validated['down'] ?? null;
        if ($down !== null) {
            $query->whereRaw('FIND_IN_SET(?, preferred_down)', [$down]);
        }

        $expectedYard = $validated['expectedyard'] ?? null;
        if ($expectedYard !== null && $expectedYard !== '' && $expectedYard !== 'open_down') {
            // Selecting "Open Down" itself means "no yardage restriction" - every
            // play matches. Otherwise, a play tagged "open_down" always matches too.
            $query->where(function ($q) use ($expectedYard) {
                $q->where('min_expected_yard', $expectedYard)->orWhere('min_expected_yard', 'open_down');
            });
        }

        $searchTerm = trim((string) ($validated['search'] ?? ''));
        if ($searchTerm !== '') {
            $needle = '%' . addcslashes($searchTerm, '%_\\') . '%';
            $query->where($searchColumn, 'like', $needle);
        }
    }

    private function respondWithPlays(
        Builder $query,
        Request $request,
        array $sorts,
        bool $isOffensive,
        int $matchId,
        callable $transform
    ): JsonResponse {
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(100, (int) $request->input('per_page', 9)));

        if ($this->playSort->requiresTotalScore($sorts)) {
            return $this->paginatedCollectionResponse(
                $query->get(),
                $sorts,
                $isOffensive,
                $matchId,
                $page,
                $perPage,
                $transform
            );
        }

        return $this->paginatedResponse($query, $page, $perPage, $transform);
    }

    private function paginatedResponse(Builder $query, int $page, int $perPage, callable $transform): JsonResponse
    {
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())
            ->map(fn ($play) => $transform($play))
            ->values()
            ->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'total' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * @param Collection<int, Play|DefensivePlay> $plays
     */
    private function paginatedCollectionResponse(
        Collection $plays,
        array $sorts,
        bool $isOffensive,
        int $matchId,
        int $page,
        int $perPage,
        callable $transform
    ): JsonResponse {
        // Same gate as SuggestionController: with RPP switched off this must
        // not keep scoring in the background and handing the Scoreboard an
        // RPP-derived order.
        if ($isOffensive && \App\Services\RppFeature::activeForMatch($matchId)) {
            [$offenseByPosition, $defenseByPosition] = $this->rppCalculator->buildBenchPlayersByPosition($matchId, false);

            $plays = $plays->map(function ($play) use ($offenseByPosition, $defenseByPosition) {
                return $this->rppCalculator->enrichPlayWithRppScore($play, $offenseByPosition, $defenseByPosition);
            });
        } else {
            $plays = $plays->map(function ($play) {
                $play->total_score = 0;

                return $play;
            });
        }

        $sorted = $this->playSort->applyCollectionSorts($plays, $sorts);
        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min($page, $lastPage);
        $offset = ($currentPage - 1) * $perPage;

        $items = $sorted->slice($offset, $perPage)
            ->map(fn ($play) => $transform($play))
            ->values()
            ->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'total' => $total,
                'current_page' => $currentPage,
                'per_page' => $perPage,
                'last_page' => $lastPage,
            ],
        ]);
    }
}
