<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Command\ProgressIndicator;
use Infocyph\Foundation\Tests\Fixtures\NoopCommandIO;

it('checks the progress bound before performing another callback', function (int $total): void {
    $progress = new ProgressIndicator(new NoopCommandIO());
    $processed = [];
    $handler = static function (int $item, int $index) use (&$processed): void {
        $processed[$index] = $item;
    };

    expect(fn() => $progress->iterate([1, 2, 3], $handler, $total))
        ->toThrow(\UnexpectedValueException::class, 'exceeded its declared total');
    expect($processed)->toBe(array_slice([1, 2, 3], 0, $total));
})->with([0, 1, 2]);
