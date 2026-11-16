<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class ExampleTest extends TestCase
{
    public function test_money_keeps_two_decimal_places(): void
    {
        $this->assertSame('10.26', Money::sum('10.125', '0.13'));
        $this->assertSame('£10.26', Money::format('10.255'));
        $this->assertSame('—', Money::format(null));
    }
}
