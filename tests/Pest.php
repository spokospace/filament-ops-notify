<?php

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spokospace\OpsNotify\Filament\Pages\OpsNotifyPage;
use Spokospace\OpsNotify\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Answers the bot-rights check the Ops Notify page makes for its status line on every render.
 * Fakes stack, so a test can call this first and still fake the calls it is actually about.
 */
function fakeBotRights(): void
{
    Http::fake(['*/getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'creator']])]);
}

/** The Settings slide-over, opened by an admin whose bot has every right. */
function settingsForm(): mixed
{
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['status' => 'creator', 'username' => 'bot']])]);
    Filament::setCurrentPanel('admin');
    test()->actingAs(test()->admin());

    return Livewire::test(OpsNotifyPage::class)->mountAction('settings');
}
