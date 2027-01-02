<?php

namespace App\Support\Todos;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class TodoAssignableUserLabel
{
    /**
     * @param  Collection<int, User>  $users
     * @return array<int, string>
     */
    public static function labelsFor(Collection $users): array
    {
        $firstNameCounts = [];

        foreach ($users as $user) {
            $token = strtolower(trim($user->firstName()));
            if ($token !== '') {
                $firstNameCounts[$token] = ($firstNameCounts[$token] ?? 0) + 1;
            }
        }

        $labels = [];
        foreach ($users as $user) {
            $labels[(int) $user->id] = self::labelFor($user, $firstNameCounts);
        }

        return $labels;
    }

    /**
     * @param  array<string, int>  $firstNameCounts lower-cased first names
     */
    public static function labelFor(User $user, array $firstNameCounts): string
    {
        $first = trim($user->firstName());
        if ($first === '') {
            return trim((string) $user->name) !== '' ? trim((string) $user->name) : 'User #'.$user->id;
        }

        $key = strtolower($first);
        if (($firstNameCounts[$key] ?? 0) > 1) {
            $last = trim($user->lastName());
            $initial = $last !== '' ? Str::upper(Str::substr($last, 0, 1)) : Str::upper(Str::substr(trim((string) $user->name), strlen($first) + 1, 1));

            return $initial !== '' ? $first.' '.$initial.'.' : $first;
        }

        return $first;
    }
}