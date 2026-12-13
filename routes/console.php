<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| The schedule only runs where a scheduler is switched on (Laravel Cloud:
| the environment's Scheduler toggle). Nothing else in the app depends on it —
| the rest of the shop was built to need no cron — so only add things here
| that also have a button somewhere.
|
| The marketing agents draft the day's posts before the shop wakes up. Safe to
| fire twice: a date gets one daily run (Agents::daily).
*/
Schedule::command('agents:run')->dailyAt('06:00')->timezone('Africa/Harare')->withoutOverlapping();

// A series past its deadline closes and pays its buyers back. The series page
// does the same the moment anyone opens it; this catches the ones nobody opens.
Schedule::command('series:settle')->hourly()->withoutOverlapping();

// "Tell me when…": new arrivals, back in stock, price drops and reminders shoppers asked LUXE for.
// Safe to run as often as you like — each alert remembers what it has already told.
Schedule::command('luxe:alerts')->hourly()->withoutOverlapping();

// LUXE comes back ONCE to a WhatsApp chat that went quiet, before its 24 hours close (after that only a
// paid template can reach them). Daytime in Harare only; each chat is claimed first, so it is safe to run often.
Schedule::command('luxe:follow-up')->hourlyAt(10)->withoutOverlapping();

// Approved drafts waiting for their posting time ("post at set times" on /admin/agents). A person approved
// each one; this only chooses WHEN. Safe to run often — a draft is posted once per platform (content_posts).
Schedule::command('agents:publish-due')->everyTenMinutes()->withoutOverlapping();

// The War Room's morning sitting: the owner's AI staff read the shop's figures and leave proposals
// (and the designers a picture) before the day starts. Nothing is done to the shop — they only propose.
// Safe to fire twice: a member sits once per Harare day. Also a button on /admin/war-room.
Schedule::command('warroom:run')->dailyAt('06:30')->timezone('Africa/Harare')->withoutOverlapping();

// The buyer asks suppliers about newly paid pieces — only when the owner switched that on (War Room → Suppliers).
Schedule::command('sourcing:run')->hourly()->withoutOverlapping();

// Payments nobody finished: ask the gateways, and close what is still open a day later so what it held goes back.
Schedule::command('payments:reconcile')->everyFifteenMinutes()->withoutOverlapping();

// The Telegram channel: series with no post yet go up (a few a run) and posts whose series changed are edited.
// Does nothing without TELEGRAM_BOT_TOKEN. Also a button on Quick process → Series.
Schedule::command('telegram:sync')->everyFiveMinutes()->withoutOverlapping();
