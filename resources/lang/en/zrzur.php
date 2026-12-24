<?php

return [
    'backup_failed' => 'Backups of a server fail',
    'backup_failed_text' => 'The last :count backups of :server did not work. Reason: :reason The last good one: :last.',
    'backup_incomplete' => 'A backup is incomplete',
    'backup_incomplete_text' => 'The last :count backups of :server were not good. The newest one lacks files or databases; the page names them. The last good one: :last.',
    'backup_late' => 'No good backup for days',
    'backup_late_text' => 'There has been no good backup of :server for days. The last good one: :last.',
    'restore_done' => 'A backup was brought back',
    'restore_done_text' => 'The backup of :date was brought back on :server.',
    'restore_failed' => 'Bringing back a backup failed',
    'restore_failed_text' => 'The backup of :date could not be brought back on :server. Reason: :reason Open the page before you start the server.',
    'backup_done' => 'A backup is done',
    'backup_done_text' => 'A backup of :server is done.',
    'storage_failed' => 'A storage has a problem',
    'storage_failed_text' => 'The backups at :storage could not be reached or did not pass the check. Reason: :reason',
    'copy_failed' => 'Second copies fail',
    'copy_failed_text' => 'The last :count backups of :server were not stored completely at the second storage. The first one has them. Reason: :reason',
    'no_good_one' => 'none yet',
];
