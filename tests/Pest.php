<?php

declare(strict_types=1);

use Igniter\Main\Events\ThemeGetActiveEvent;
use Igniter\User\Models\User;
use Illuminate\Support\Facades\Event;
use SamPoyigi\Testbench\TestCase;

uses(TestCase::class)
    ->beforeEach(function(): void {
        // The shared testbench database can hold another package's default theme row
        // (the storefront tests commit storefront-fixture), which would win over the
        // theme booted by the testbench, so pin the active theme explicitly.
        Event::listen(ThemeGetActiveEvent::eventName(), fn(): string => 'igniter-orange');
    })
    ->in(__DIR__);

function actingAsSuperUser()
{
    return test()->actingAs(User::factory()->superUser()->create(), 'igniter-admin');
}
