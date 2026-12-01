<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('ems:maintain reconcile-capacity')->hourly()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
