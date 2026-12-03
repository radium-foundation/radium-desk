<?php

namespace App\Services\Operations\AgentPerformance;

/**
 * First names for compact Telegram lines.
 *
 * A shared first name gains the shortest last-name prefix that makes the
 * label unique. If the last name cannot separate two people, the user id is
 * appended so the label is never ambiguous.
 */
final class StaffDisplayNames
{
    /**
     * @param  list<array{id: int, name: string}>  $people
     * @return array<int, string>
     */
    public function labels(array $people): array
    {
        $parsed = [];

        foreach ($people as $person) {
            $parts = preg_split('/\s+/u', trim($person['name'])) ?: [];
            $parts = array_values(array_filter(
                $parts,
                static fn (string $part): bool => $part !== '',
            ));
            $first = $parts[0] ?? trim($person['name']);
            $last = count($parts) > 1 ? (string) $parts[array_key_last($parts)] : '';
            $parsed[] = [
                'id' => $person['id'],
                'first' => $first === '' ? 'Staff' : $first,
                'last' => $last,
            ];
        }

        $groups = [];

        foreach ($parsed as $person) {
            $groups[mb_strtolower($person['first'])][] = $person;
        }

        $labels = [];

        foreach ($groups as $group) {
            if (count($group) === 1) {
                $labels[$group[0]['id']] = $group[0]['first'];

                continue;
            }

            foreach ($this->disambiguate($group) as $id => $label) {
                $labels[$id] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  list<array{id: int, first: string, last: string}>  $group
     * @return array<int, string>
     */
    private function disambiguate(array $group): array
    {
        $longest = 0;

        foreach ($group as $person) {
            $longest = max($longest, mb_strlen($person['last']));
        }

        for ($length = 1; $length <= $longest; $length++) {
            $labels = [];
            $seen = [];
            $unique = true;

            foreach ($group as $person) {
                if ($person['last'] === '') {
                    $unique = false;
                    break;
                }

                $label = $person['first'].' '.mb_substr($person['last'], 0, $length);
                $key = mb_strtolower($label);

                if (isset($seen[$key])) {
                    $unique = false;
                    break;
                }

                $seen[$key] = true;
                $labels[$person['id']] = $label;
            }

            if ($unique && count($labels) === count($group)) {
                return $labels;
            }
        }

        $labels = [];

        foreach ($group as $person) {
            $labels[$person['id']] = $person['first'].' #'.$person['id'];
        }

        return $labels;
    }
}
