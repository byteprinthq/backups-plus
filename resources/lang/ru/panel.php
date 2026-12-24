<?php

// The names of rights and settings are given to the panel once for everybody, in English. The extension Languages puts these in their place.
$english = require __DIR__.'/../en/settings.php';
$ours = require __DIR__.'/settings.php';
// Single words stay with the panel's own translation.
$whole = array_filter($english, fn (string $text, string $key): bool => str_contains($text, ' ') && isset($ours[$key]), ARRAY_FILTER_USE_BOTH);

return array_combine($whole, array_map(fn (string $key): string => $ours[$key], array_keys($whole)));
