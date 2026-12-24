<?php

return [
    'server_subject' => 'Backups of :name are failing',
    'server_text' => 'The last :count tries did not work. The last good backup is from :last (UTC).',
    'place_subject' => 'The backups at :name have a problem',
    'place_text' => 'The regular check of the storage :name did not pass. Look at it soon, before a backup is needed.',
    'reason' => 'Reason: :reason',
    'open' => 'Open the backups',
    'copy_subject' => 'The second copies of :name are failing',
    'copy_text' => 'The last :count backups were not stored completely at the second storage. The first storage has them.',
];
