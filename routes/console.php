<?php
use Illuminate\Support\Facades\Schedule;
Schedule::command('christmas:publish')->everySecond()->withoutOverlapping(1)->when(fn()=>app(\App\Services\ChristmasGameService::class)->enabled());
