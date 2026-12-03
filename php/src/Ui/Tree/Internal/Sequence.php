<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree\Internal;

/**
 * @internal
 */
final class Sequence
{
    /**
     * The positions of one longest strictly increasing subsequence of `$values` (O(n log n)). The children of a
     * container whose old positions form it can stay where they are; only the others have to move.
     *
     * @param list<int> $values
     *
     * @return array<int, true> the positions in `$values` that belong to it
     */
    public static function longestIncreasing(array $values): array
    {
        /** @var list<int> $tails position in $values of the last element of the best run of each length */
        $tails = [];
        /** @var array<int, int> $previous position of the element before each one in its best run */
        $previous = [];

        foreach ($values as $position => $value) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($values[$tails[$middle]] < $value) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            if ($low > 0) {
                $previous[$position] = $tails[$low - 1];
            }
            $tails[$low] = $position;
        }

        $kept = [];
        $position = $tails === [] ? null : $tails[count($tails) - 1];
        while ($position !== null) {
            $kept[$position] = true;
            $position = $previous[$position] ?? null;
        }

        return $kept;
    }
}
