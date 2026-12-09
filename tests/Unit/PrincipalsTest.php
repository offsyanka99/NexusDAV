<?php

namespace Tests\Unit;

use App\Support\Principals;
use PHPUnit\Framework\TestCase;

class PrincipalsTest extends TestCase
{
    public function test_username_reads_a_principal_uri_and_nothing_else(): void
    {
        $this->assertSame('ada', Principals::username('principals/ada'));
        $this->assertNull(Principals::username('calendars/ada'));
        $this->assertNull(Principals::username('ada'));
        $this->assertNull(Principals::username('principals/'));
        $this->assertNull(Principals::username(''));
    }
}
