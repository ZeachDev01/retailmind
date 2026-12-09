<?php

namespace App\Backup;

/** Setting keys retained for the historical weekly-backup migration. */
final class ScheduledBackupSettings
{
    public const WEEKDAY_KEY = 'backup_schedule_weekday';
    public const TIME_KEY = 'backup_schedule_time';
    public const DESTINATION_KEY = 'backup_destination_path';
    public const LAST_SUCCESS_KEY = 'backup_schedule_last_success_at';
    public const LAST_ATTEMPT_KEY = 'backup_schedule_last_attempt_at';
    public const LAST_OUTCOME_KEY = 'backup_schedule_last_outcome';
    public const LAST_MESSAGE_KEY = 'backup_schedule_last_message';
    public const LAST_BACKUP_ID_KEY = 'backup_schedule_last_backup_id';
    public const CATCHUP_CHECKED_KEY = 'backup_schedule_catchup_checked_at';

    public const DEFAULT_WEEKDAY = 0;
    public const DEFAULT_TIME = '23:00';
}
