<?php

namespace Tests;

use App\Domain\Licensing\Licence;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Licence::forget(); // the licence state is remembered for a minute; each test starts clean
    }
}
