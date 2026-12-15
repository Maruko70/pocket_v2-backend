<?php

use App\Jobs\MarkNoShowReservationsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    app(\App\Services\DoctorStatusService::class)->checkAndUpdateStatuses();
})->everyFiveMinutes()->timezone('Africa/Khartoum'); // opens and suspends doctors at 00:00; retries if a run is missed

Schedule::call(function () {
    MarkNoShowReservationsJob::dispatchSync(); // the server has no queue worker
})->dailyAt('01:00')->timezone('Africa/Khartoum');

Schedule::call(function () {
    \App\Jobs\SendReservationRemindersJob::dispatchSync();
})->everyFiveMinutes()->timezone('Africa/Khartoum');
