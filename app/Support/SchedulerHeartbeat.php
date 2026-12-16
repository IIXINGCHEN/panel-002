<?php

namespace App\Support;

/** The scheduler's heartbeat key, kept for code outside this repo that reads it. Use Heartbeat::Scheduler here. */
final class SchedulerHeartbeat
{
    public const string KEY = 'system:scheduler-heartbeat';
}
