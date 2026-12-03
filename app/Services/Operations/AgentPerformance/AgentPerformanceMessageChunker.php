<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceMessageChunker
{
    public const TELEGRAM_LIMIT = 4096;

    /**
     * @return list<string>
     */
    public function chunk(string $message, int $limit = self::TELEGRAM_LIMIT): array
    {
        $limit = max(1, $limit);
        $normalized = str_replace(["\r\n", "\r"], "\n", $message);

        if (mb_strlen($normalized) <= $limit) {
            return [$normalized];
        }

        $chunks = [];
        $current = '';

        foreach (explode("\n", $normalized) as $line) {
            if (mb_strlen($line) > $limit) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }

                foreach ($this->splitLongLine($line, $limit) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            $candidate = $current === '' ? $line : $current."\n".$line;

            if (mb_strlen($candidate) <= $limit) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
            }

            $current = $line;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks === [] ? [''] : $chunks;
    }

    /**
     * @return list<string>
     */
    private function splitLongLine(string $line, int $limit): array
    {
        $pieces = [];
        $remaining = $line;

        while (mb_strlen($remaining) > $limit) {
            $pieces[] = mb_substr($remaining, 0, $limit);
            $remaining = mb_substr($remaining, $limit);
        }

        if ($remaining !== '') {
            $pieces[] = $remaining;
        }

        return $pieces;
    }
}
