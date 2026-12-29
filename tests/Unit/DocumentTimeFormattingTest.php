<?php

namespace Tests\Unit;

use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class DocumentTimeFormattingTest extends TestCase
{
    public function test_route_stop_timestamps_are_rendered_as_hours_instead_of_year_prefixes(): void
    {
        $action = (new ReflectionClass(GenerateInstitutionalDocumentAction::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($action, 'hhmm');
        foreach ([
            ['2026-12-27T22:34:56.000Z', '22:34'],
            ['2026-12-27 09:05:00', '09:05'],
            ['08:00:00', '08:00'],
            ['18:30', '18:30'],
            [null, ''],
            ['', ''],
        ] as [$value, $expected]) {
            $this->assertSame($expected, $method->invoke($action, $value));
        }
    }
}
