<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\Player;
use App\Models\PlayerOverall;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:100',
        ]);

        $q = trim((string) ($validated['q'] ?? ''));

        if ($q === '') {
            return response()->json([
                'query' => '',
                'players' => [],
                'clubs' => [],
            ]);
        }

        $needle = mb_strtolower($q);
        $prefix = $needle . '%';
        $contains = '%' . $needle . '%';

        $playerRows = Player::query()
            ->select(
                'players.id',
                'players.name',
                'players.fd_name',
                'players.manual_display_name',
                'players.slug',
                'players.position_id',
                'clubs.name as club_name',
                DB::raw('COALESCE(manual_pos.short_label, fd_pos.short_label, base_pos.short_label) as position'),
                'players.fd_position_id',
                'players.manual_position_id',
            )
            ->selectRaw(
                "CASE
            WHEN LOWER(COALESCE(players.manual_display_name, players.fd_name, players.name)) = ? THEN 0
            WHEN LOWER(COALESCE(players.manual_display_name, players.fd_name, players.name)) LIKE ? THEN 1
            WHEN LOWER(players.slug) LIKE ? THEN 2
            ELSE 3
        END as match_rank",
                [$needle, $prefix, $prefix]
            )
            ->leftJoin('clubs', 'clubs.id', '=', 'players.club_id')
            ->where(function ($query) {
                $query
                    ->whereNull('players.club_id')
                    ->orWhere('clubs.is_current_premier_league', true);
            })
            ->leftJoin('positions as base_pos', 'base_pos.id', '=', 'players.position_id')
            ->leftJoin('positions as fd_pos', 'fd_pos.id', '=', 'players.fd_position_id')
            ->leftJoin('positions as manual_pos', 'manual_pos.id', '=', 'players.manual_position_id')
            ->where(function ($query) use ($contains) {
                $query
                    ->whereRaw('LOWER(COALESCE(players.manual_display_name, players.fd_name, players.name)) LIKE ?', [$contains])
                    ->orWhereRaw('LOWER(players.slug) LIKE ?', [$contains]);
            })
            ->orderBy('match_rank')
            ->orderByRaw('COALESCE(players.manual_display_name, players.fd_name, players.name)')
            ->limit(8)
            ->get();

        $players = $playerRows
            ->map(function ($player) {
                $pid = (int) $player->id;

                $persistedOverall = PlayerOverall::query()
                    ->where('player_id', $pid)
                    ->first();

                $overall = $persistedOverall
                    ? (float) $persistedOverall->overall
                    : null;

                return [
                    'id' => $pid,
                    'name' => (string) $player->effective_name,
                    'slug' => $player->slug ? (string) $player->slug : null,
                    'position' => $player->position ? (string) $player->position : null,
                    'club' => $player->club_name ? (string) $player->club_name : null,
                    'overall' => $overall,
                    'match_rank' => (int) $player->match_rank,
                ];
            })
            ->sort(function ($a, $b) {
                if ($a['match_rank'] !== $b['match_rank']) {
                    return $a['match_rank'] <=> $b['match_rank'];
                }

                $aOverall = $a['overall'] ?? -1;
                $bOverall = $b['overall'] ?? -1;

                if ($aOverall !== $bOverall) {
                    return $bOverall <=> $aOverall;
                }

                return strcmp($a['name'], $b['name']);
            })
            ->values()
            ->map(function ($player) {
                unset($player['match_rank']);

                return $player;
            });

        $clubs = Club::query()
            ->currentPremierLeague()
            ->select('id', 'name', 'slug')
            ->where(function ($query) use ($contains) {
                $query
                    ->whereRaw('LOWER(name) LIKE ?', [$contains])
                    ->orWhereRaw('LOWER(slug) LIKE ?', [$contains]);
            })
            ->orderByRaw(
                "CASE
                    WHEN LOWER(name) = ? THEN 0
                    WHEN LOWER(name) LIKE ? THEN 1
                    WHEN LOWER(slug) LIKE ? THEN 2
                    ELSE 3
                END",
                [$needle, $prefix, $prefix]
            )
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(function ($club) {
                return [
                    'id' => (int) $club->id,
                    'name' => (string) $club->name,
                    'slug' => (string) $club->slug,
                ];
            })
            ->values();

        return response()->json([
            'query' => $q,
            'players' => $players,
            'clubs' => $clubs,
        ]);
    }
}
