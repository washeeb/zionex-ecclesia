<?php

namespace App\Office;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * A person's own back-office settings, on every computer: the menu look (across the top or at the side), light or
 * dark, their favourite pages, and how their Church Portal is arranged.
 *
 * Not written to the audit trail (decision 2026-12-09): they change nothing in the church's records, only how the
 * screens look for that one person, and dragging portal panels about would bury the trail in noise.
 */
final class Preferences
{
    public const DEFAULTS = ['look' => 'side', 'appearance' => 'system', 'favourites' => [], 'portal' => null];

    /** @return array{look: string, appearance: string, favourites: list<array{url: string, label: string}>, portal: array<string, mixed>|null} */
    public function of(User $user): array
    {
        return array_merge(self::DEFAULTS, array_intersect_key($user->office_prefs ?? [], self::DEFAULTS));
    }

    public function set(User $user, array $changes): array
    {
        $data = Validator::make($changes, [
            'look' => 'sometimes|in:top,side',
            'appearance' => 'sometimes|in:system,light,dark',
            'portal' => 'sometimes|nullable|array',
            'portal.cols' => 'required_with:portal|in:2,3',
            'portal.panels' => 'required_with:portal|array|max:20',
            'portal.panels.*.id' => 'required|string|max:40',
            'portal.panels.*.col' => 'required|integer|min:0|max:2',
            'portal.panels.*.hidden' => 'required|boolean',
            'portal.tiles' => 'sometimes|array|max:8',
            'portal.tiles.*.url' => ['required', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_?=&.-]*$#'],
            'portal.tiles.*.label' => 'required|string|max:80',
        ])->validate();

        return $this->save($user, array_merge($this->of($user), $data));
    }

    /** Add the page to the favourites, or take it off when it is there already. At most 20. */
    public function toggleFavourite(User $user, string $url, string $label): array
    {
        Validator::make(['url' => $url, 'label' => $label], [
            'url' => ['required', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_?=&.-]*$#'],
            'label' => 'required|string|max:80',
        ])->validate();
        $prefs = $this->of($user);
        $path = strtok($url, '?');
        $there = collect($prefs['favourites'])->contains(fn ($f) => strtok($f['url'], '?') === $path);
        $prefs['favourites'] = $there
            ? collect($prefs['favourites'])->reject(fn ($f) => strtok($f['url'], '?') === $path)->values()->all()
            : collect($prefs['favourites'])->push(['url' => $url, 'label' => $label])->take(-20)->values()->all();

        return $this->save($user, $prefs);
    }

    private function save(User $user, array $prefs): array
    {
        $user->forceFill(['office_prefs' => $prefs])->saveQuietly();

        return $prefs;
    }
}
