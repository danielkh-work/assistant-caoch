<?php

namespace App\Http\Controllers;

use App\Http\Responses\BaseResponse;
use App\Models\TeamGroup;
use App\Models\LeagueTeam;
use App\Support\LeagueOwnership;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TeamGroupController extends Controller
{
    /**
     * Every endpoint here takes a bare id - a team id or a group id - and
     * nothing used to check who owned it. Any signed-in coach could list,
     * rename and delete another coach's personnel groups by guessing ids.
     * The permission middleware is no help: head_coach holds Spatie's '*'
     * wildcard, so team_group.edit and team_group.delete pass for everyone.
     *
     * Ownership runs team -> league -> league.user_id, via the same helper the
     * league endpoints use, which resolves assistant coaches and QBs through
     * their head coach.
     */
    private function assertTeamIsOwned(int $teamId): LeagueTeam
    {
        $team = LeagueTeam::query()->whereKey($teamId)->firstOrFail();

        $league = LeagueOwnership::leagueForHeadCoach((int) $team->league_id);
        LeagueOwnership::assertLeagueOwnedByHeadCoach($league);

        return $team;
    }

    /** The same check, reached through the group's own team. */
    private function assertGroupIsOwned(TeamGroup $group): void
    {
        $this->assertTeamIsOwned((int) $group->team_id);
    }

    public function index($teamId)
    {
        $this->assertTeamIsOwned((int) $teamId);

        $teamId = (int) $teamId;

        $groups = TeamGroup::where('team_id', $teamId)
            ->orderBy('created_at', 'desc')
            ->get();

        $this->embedPlayerDisplayFields($groups);

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, 'Team groups fetched', $groups);
    }

    /**
     * Embeds each group member's current name/number/position (resolved live from
     * TeamPlayer, falling back to the linked Player) into the stored `players` /
     * `practice_players` arrays, so the UI never has to cross-reference a separate,
     * possibly-partial roster cache (e.g. a paginated player picker) just to display
     * a saved group's member names. The group's own saved position *assignment*
     * (the `positions` key on each entry) is left untouched and still wins as the
     * displayed position.
     *
     * @param \Illuminate\Support\Collection<int, TeamGroup> $groups
     */
    private function embedPlayerDisplayFields($groups): void
    {
        $ids = [];
        foreach ($groups as $group) {
            foreach (['players', 'practice_players'] as $col) {
                foreach ((array) ($group->{$col} ?? []) as $entry) {
                    $id = is_array($entry) ? ($entry['id'] ?? null) : $entry;
                    if ($id !== null && $id !== '') {
                        $ids[] = (int) $id;
                    }
                }
            }
        }

        if (empty($ids)) {
            return;
        }

        $teamPlayers = \App\Models\TeamPlayer::whereIn('id', array_values(array_unique($ids)))
            ->with('player')
            ->get()
            ->keyBy('id');

        foreach ($groups as $group) {
            foreach (['players', 'practice_players'] as $col) {
                $raw = $group->{$col};
                if (!is_array($raw)) {
                    continue;
                }

                $group->{$col} = array_map(function ($entry) use ($teamPlayers) {
                    $id = is_array($entry) ? ($entry['id'] ?? null) : $entry;
                    $assignedPosition = is_array($entry) ? ($entry['positions'] ?? null) : null;

                    $tp = ($id !== null && $id !== '') ? $teamPlayers->get((int) $id) : null;
                    $name = null;
                    $number = null;
                    $position = $assignedPosition;

                    if ($tp) {
                        $name = ($tp->name !== null && $tp->name !== '')
                            ? $tp->name
                            : ($tp->player?->name ?: null);
                        $number = $tp->number;
                        if ($position === null || $position === '') {
                            $position = $tp->position ?: null;
                        }
                    }

                    return [
                        'id'        => $id,
                        'positions' => $assignedPosition,
                        'name'      => $name,
                        'number'    => $number,
                        'position'  => $position,
                    ];
                }, $raw);
            }
        }
    }

    /**
     * A group may only be Active when its roster is exactly full: a 7/11/12
     * segment needs exactly that many players.
     *
     * This used to demote the group to 'inactive' behind the coach's back. The
     * row saved fine, but the list defaults to the Active tab, so from the
     * coach's seat the group they had just saved had vanished. Refuse instead,
     * and say what is missing - the coach can set Status to Inactive and save
     * the partial group, which is still a legitimate thing to want.
     */
    private function guardRequestedStatus(
        string $requestedStatus,
        int $playerCount,
        int $groupLevel,
        bool $statusWasRequested
    ): string {
        if ($requestedStatus !== 'active' || $playerCount === $groupLevel) {
            return $requestedStatus;
        }

        // Only a status the caller actually sent is a choice worth defending.
        // When none was sent, 'active' is just this controller's default and
        // there is no coach decision to override - quietly store the group as
        // inactive, exactly as before, rather than failing a request that
        // asked for nothing.
        if (! $statusWasRequested) {
            return 'inactive';
        }

        $short = $groupLevel - $playerCount;
        $detail = $short > 0
            ? "It has {$playerCount} of {$groupLevel}: add {$short} more player".($short === 1 ? '' : 's').'.'
            : 'It has '.$playerCount." of {$groupLevel}: remove ".abs($short).' player'.(abs($short) === 1 ? '' : 's').'.';

        throw ValidationException::withMessages([
            'status' => ["This group cannot be Active until its roster is full. {$detail} You can save it as Inactive and activate it once the roster is complete."],
        ]);
    }

    public function store(Request $request, $teamId)
    {
        $teamId = (int) $teamId;
        $this->assertTeamIsOwned($teamId);

        $request->validate([
            'group_name'      => 'required|string|max:255',
            'description'     => 'nullable|string',
            'type'            => 'required|string',
            'group_level'     => 'required|integer|in:7,11,12',
            'status'          => 'nullable|string',
            'player_ids'      => 'nullable|array',
            'player_ids.*'    => 'integer',
            'player_positions'=> 'nullable|array',
            'league_id'       => 'nullable|integer',
        ]);

        $positionsMap = $request->player_positions ?? [];
        $players = collect($request->player_ids ?? [])
            ->map(fn ($id) => ['id' => (int) $id, 'positions' => $positionsMap[(string)(int)$id] ?? null])
            ->values()
            ->all();

        $playerCount     = count($players);
        $groupLevel      = (int) $request->group_level;
        $statusWasRequested = $request->filled('status');
        $requestedStatus = $request->status ?? 'active';
        $finalStatus     = $this->guardRequestedStatus($requestedStatus, $playerCount, $groupLevel, $statusWasRequested);

        $group = TeamGroup::create([
            'team_id'     => $teamId,
            'league_id'   => $request->league_id,
            'group_name'  => $request->group_name,
            'description' => $request->description,
            'type'        => $request->type,
            'group_level' => $groupLevel,
            'status'      => $finalStatus,
            'players'     => $players ?: null,
        ]);

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, 'Team group created', $group);
    }

    public function update(Request $request, $id)
    {
        $id = (int) $id;

        $group = TeamGroup::findOrFail($id);
        $this->assertGroupIsOwned($group);

        $request->validate([
            'group_name'      => 'required|string|max:255',
            'description'     => 'nullable|string',
            'type'            => 'required|string',
            'group_level'     => 'required|integer|in:7,11,12',
            'status'          => 'nullable|string',
            'player_ids'      => 'nullable|array',
            'player_ids.*'    => 'integer',
            'player_positions'=> 'nullable|array',
        ]);

        $positionsMap = $request->player_positions ?? [];
        $players = collect($request->player_ids ?? [])
            ->map(fn ($id) => ['id' => (int) $id, 'positions' => $positionsMap[(string)(int)$id] ?? null])
            ->values()
            ->all();

        $statusWasRequested = $request->filled('status');
        $requestedStatus = $request->status ?? $group->status;
        $playerCount = count($players);
        $groupLevel  = (int) $request->group_level;
        $finalStatus = $this->guardRequestedStatus((string) $requestedStatus, $playerCount, $groupLevel, $statusWasRequested);

        $group->update([
            'group_name'  => $request->group_name,
            'description' => $request->description,
            'type'        => $request->type,
            'group_level' => $groupLevel,
            'status'      => $finalStatus,
            'players'     => $players ?: null,
        ]);

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, 'Team group updated', $group->fresh());
    }

    public function destroy($id)
    {
        $id = (int) $id;

        $group = TeamGroup::findOrFail($id);
        $this->assertGroupIsOwned($group);
        $group->delete();

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, 'Team group deleted');
    }

    public function players(Request $request, $teamId)
    {
        $teamId = (int) $teamId;

        $team = $this->assertTeamIsOwned($teamId);
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(500, (int) $request->input('per_page', 10)));

        if ((int) ($team->is_practice ?? 0) === 1) {
            $ptpRows = \App\Models\PracticeTeamPlayer::where('team_id', $teamId)->get();

            // Two-source positions lookup.
            // Source 1: practice team's OWN team_players (covers players added directly
            //   via Add Player — their positions live under team_id=practice_team_id).
            // Source 2: league's My Team (type=1, not practice) — covers players imported
            //   from the main roster. My Team data overrides Source 1 when non-empty.
            // PTP.player_id may be TeamPlayer.id OR players.id depending on when the
            // practice team was created, so we index by both keys.
            $positionsMap = [];

            $practiceOwnTPs = \App\Models\TeamPlayer::where('team_id', $teamId)
                ->with(['teamPlayerPosition' => fn ($q) => $q->orderBy('sort'), 'player.playerPosition'])
                ->get();

            foreach ($practiceOwnTPs as $tp) {
                $pos = $tp->teamPlayerPosition->pluck('position_name')->filter()->values()->all();
                // A brand-new player has no team_player_position pivot rows yet (those are
                // only created by the separate position-assignment flow) - fall back to the
                // player's own position relation so they aren't shown with no position at all.
                if (empty($pos) && $tp->player) {
                    $pos = $tp->player->playerPosition->pluck('position_name')->filter()->values()->all();
                }
                $positionsMap['id:' . $tp->id] = $pos;
                if ($tp->player_id) {
                    $positionsMap['pid:' . $tp->player_id] = $pos;
                }
            }

            $myTeam = \App\Models\LeagueTeam::where('league_id', $team->league_id)
                ->where('type', 1)
                ->where(function ($q) { $q->where('is_practice', 0)->orWhereNull('is_practice'); })
                ->first();

            if ($myTeam) {
                $myTPs = \App\Models\TeamPlayer::where('team_id', $myTeam->id)
                    ->with(['teamPlayerPosition' => fn ($q) => $q->orderBy('sort'), 'player.playerPosition'])
                    ->get();

                foreach ($myTPs as $tp) {
                    $pos = $tp->teamPlayerPosition->pluck('position_name')->filter()->values()->all();
                    if (empty($pos) && $tp->player) {
                        $pos = $tp->player->playerPosition->pluck('position_name')->filter()->values()->all();
                    }
                    // My Team overrides practice-team entry only when it has richer data
                    if (!empty($pos) || !isset($positionsMap['id:' . $tp->id])) {
                        $positionsMap['id:' . $tp->id] = $pos;
                    }
                    if ($tp->player_id && (!empty($pos) || !isset($positionsMap['pid:' . $tp->player_id]))) {
                        $positionsMap['pid:' . $tp->player_id] = $pos;
                    }
                }
            }

            // Deduplicate by name, preferring records with positions.
            // Some practice teams store each player twice (orphaned + valid FK).
            $byName = [];
            foreach ($ptpRows as $p) {
                $positions = $positionsMap['pid:' . $p->player_id]
                    ?? $positionsMap['id:' . $p->player_id]
                    ?? [];

                $nameKey = mb_strtolower(trim($p->name ?? ''));

                $entry = [
                    'id'             => $p->id,
                    'name'           => $p->name,
                    'number'         => $p->number,
                    'position'       => $p->position,
                    'position_value' => $p->position_value,
                    'rpp'            => $p->rpp,
                    'type'           => $p->type,
                    'positions'      => $positions,
                ];

                if (!isset($byName[$nameKey]) || (!empty($positions) && empty($byName[$nameKey]['positions']))) {
                    $byName[$nameKey] = $entry;
                }
            }

            $players = array_values($byName);
            $total = count($players);
            $paginatedPlayers = array_slice($players, ($page - 1) * $perPage, $perPage);

            $pagination = [
                'total' => $total,
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => (int) ceil($total / $perPage),
            ];

            return new BaseResponse(
                STATUS_CODE_OK,
                STATUS_CODE_OK,
                'Players fetched',
                $paginatedPlayers,
                null,
                null,
                $pagination,
                true
            );
        }

        $paginator = \App\Models\TeamPlayer::where('team_id', $teamId)
            ->with(['teamPlayerPosition' => fn ($q) => $q->orderBy('sort'), 'player.playerPosition'])
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $players = $paginator->getCollection()->map(function ($p) {
            $positions = isset($p->teamPlayerPosition)
                ? $p->teamPlayerPosition->pluck('position_name')->filter()->values()->all()
                : [];
            // A brand-new player has no team_player_position pivot rows yet (those are only
            // created by the separate position-assignment flow) - fall back to the player's
            // own position relation, same as TeamController::teamPlayerEditRowFormat().
            if (empty($positions) && $p->player) {
                $positions = $p->player->playerPosition->pluck('position_name')->filter()->values()->all();
            }

            return [
                'id'             => $p->id,
                'name'           => $p->name ?? $p->player_name ?? null,
                'number'         => $p->number ?? null,
                'position'       => $p->position ?? $p->player_position ?? null,
                'position_value' => $p->position_value ?? null,
                'rpp'            => $p->rpp ?? null,
                'type'           => $p->type ?? null,
                'positions'      => $positions,
            ];
        })->values()->all();

        $pagination = [
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
        ];

        return new BaseResponse(
            STATUS_CODE_OK,
            STATUS_CODE_OK,
            'Players fetched',
            $players,
            null,
            null,
            $pagination,
            true
        );
    }

    public function importToGame(Request $request, $gameId)
    {
        $gameId = (int) $gameId;

        $request->validate([
            'group_ids'    => 'required|array',
            'group_ids.*'  => 'integer',
            'team_id'      => 'required|integer',
            'team_type'    => 'nullable|integer',
            'league_id'    => 'nullable|integer',
            'is_practice'  => 'nullable',
        ]);

        // Copying groups into a game writes rows; scope it to the caller's own
        // team, and refuse any group id that is not theirs rather than quietly
        // importing a stranger's roster.
        $this->assertTeamIsOwned((int) $request->team_id);

        $isPractice = filter_var($request->is_practice ?? false, FILTER_VALIDATE_BOOLEAN);
        $teamType   = (int) ($request->team_type ?? 1);
        $gameType   = $isPractice ? 2 : 1;
        $playerCol  = $isPractice ? 'practice_player_id' : 'player_id';
        $created = [];
        $skipped = [];

        foreach ($request->group_ids as $groupId) {
            $teamGroup = TeamGroup::find((int) $groupId);
            // Skip anything that is not this team's own group, so a stranger's
            // id in the list imports nothing rather than copying their roster.
            if (! $teamGroup || (int) $teamGroup->team_id !== (int) $request->team_id) {
                $skipped[] = $groupId;
                continue;
            }

            $alreadyExists = \App\Models\PersionalGrouping::where('game_id', $gameId)
                ->whereNotNull('source_team_group_id')
                ->where('source_team_group_id', $teamGroup->id)
                ->exists();

            if ($alreadyExists) {
                $skipped[] = $groupId;
                continue;
            }

            $gameGroup = \App\Models\PersionalGrouping::withoutEvents(function () use ($teamGroup, $gameId, $request, $isPractice) {
                return \App\Models\PersionalGrouping::create([
                    'game_id'                  => $gameId,
                    'team_id'                  => (int) $request->team_id,
                    'league_id'                => $request->league_id ? (int) $request->league_id : null,
                    'group_name'               => $teamGroup->group_name,
                    'type'                     => $teamGroup->type,
                    'players'                  => $isPractice ? null : $teamGroup->players,
                    'practice_players'         => $isPractice ? $teamGroup->players : null,
                    'group_level'              => $isPractice ? 2 : 1,
                    'status'                   => 'active',
                    'source_team_group_id'     => $teamGroup->id,
                    'roster_repair_player_ids' => null,
                ]);
            });

            $rawPlayers = $teamGroup->players;
            $slotType   = str_contains(strtolower($teamGroup->type ?? ''), 'offen') ? 'offensive' : 'defensive';
            $playerIds  = collect(is_array($rawPlayers) ? $rawPlayers : [])
                ->map(fn ($p) => is_array($p) ? (int) ($p['id'] ?? 0) : (int) $p)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            // Only create configure rows if the group has the correct roster size.
            // A group with the wrong size will be demoted to inactive by syncStatusesForConfigureLanding
            // on the next fetch; demote it immediately here so configure rows are never created for it.
            $playerCount  = count($playerIds);
            $groupIsValid = $isPractice
                ? in_array($playerCount, [7, 11, 12])
                : ($playerCount === \App\Models\PersionalGrouping::leagueNonPracticePlayerLimitForGroup($gameGroup));

            if (!$groupIsValid) {
                $gameGroup->status = 'inactive';
                $gameGroup->saveQuietly();
                $created[] = $gameGroup->fresh();
                continue;
            }

            foreach ($playerIds as $playerId) {
                \App\Models\ConfiguredPlayingTeamPlayer::firstOrCreate(
                    [
                        'match_id'  => $gameId,
                        'team_id'   => (int) $request->team_id,
                        'team_type' => $teamType,
                        'game_type' => $gameType,
                        $playerCol  => $playerId,
                    ],
                    ['type' => $slotType]
                );
            }

            $created[] = $gameGroup->fresh();
        }

        return new BaseResponse(
            STATUS_CODE_OK,
            STATUS_CODE_OK,
            'Groups imported',
            ['created' => $created, 'skipped' => $skipped]
        );
    }
}
