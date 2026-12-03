<?php

declare(strict_types=1);
$started = hrtime(true);

$count =  0;
while ($count <= 50000000) {
    $count++;
}

echo $count . " in " . round((hrtime(true) - $started) / 1e6, 1);
