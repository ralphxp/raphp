<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Tree;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Ui\Tree\Internal\Sequence;

/**
 * The longest increasing run, which decides which children stay put when a container's children are reordered.
 */
final class SequenceTest extends TestCase
{
    /**
     * @return iterable<string, array{list<int>, list<int>}>
     */
    public static function cases(): iterable
    {
        yield 'empty' => [[], []];
        yield 'one' => [[7], [0]];
        yield 'in order' => [[0, 1, 2, 3], [0, 1, 2, 3]];
        yield 'reversed' => [[3, 2, 1, 0], [3]];
        yield 'one moved to the end' => [[0, 2, 3, 4, 1], [0, 1, 2, 3]];
        yield 'one moved to the front' => [[4, 0, 1, 2, 3], [1, 2, 3, 4]];
        yield 'equal values are not increasing' => [[1, 1, 1], [2]];
        yield 'gaps' => [[10, 3, 20, 4, 30], [1, 3, 4]];
    }

    /**
     * @param list<int> $values
     * @param list<int> $positions
     */
    #[DataProvider('cases')]
    public function testItFindsTheLongestRun(array $values, array $positions): void
    {
        $found = array_keys(Sequence::longestIncreasing($values));
        sort($found);

        self::assertSame($positions, $found);
    }

    public function testOnRandomInputsItIsIncreasingAndAsLongAsTheLongestFoundByTryingEverySubset(): void
    {
        mt_srand(4242);
        for ($round = 0; $round < 300; ++$round) {
            $length = mt_rand(0, 10);
            $values = [];
            for ($i = 0; $i < $length; ++$i) {
                $values[] = mt_rand(0, 6);
            }

            $positions = array_keys(Sequence::longestIncreasing($values));
            sort($positions);
            $run = array_map(static fn(int $position): int => $values[$position], $positions);
            for ($i = 1; $i < count($run); ++$i) {
                self::assertLessThan($run[$i], $run[$i - 1], 'increasing: ' . json_encode($values));
            }
            self::assertSame(self::bruteForce($values), count($run), 'longest: ' . json_encode($values));
        }
    }

    /**
     * @param list<int> $values
     */
    private static function bruteForce(array $values): int
    {
        $best = 0;
        $count = count($values);
        for ($mask = 0; $mask < (1 << $count); ++$mask) {
            $last = PHP_INT_MIN;
            $length = 0;
            $increasing = true;
            for ($i = 0; $i < $count; ++$i) {
                if (($mask >> $i & 1) === 1) {
                    if ($values[$i] <= $last) {
                        $increasing = false;

                        break;
                    }
                    $last = $values[$i];
                    ++$length;
                }
            }
            if ($increasing) {
                $best = max($best, $length);
            }
        }

        return $best;
    }
}
