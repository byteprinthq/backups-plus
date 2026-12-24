<?php

// A step that stumbled and is tried again says so on the page, with the reason. Inside a test panel with the extension
// installed: php retry.php (the database is rolled back; nothing is backed up).
declare(strict_types=1);

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::beginTransaction();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$server = Pterodactyl\Models\Server::query()->first() ?? exit("no server on this panel\n");
$run = Backups\Run::query()->create(['kind' => 'forget', 'uuid' => $server->uuid, 'node_id' => $server->node_id, 'status' => 'running', 'data' => [], 'tries' => 0, 'step' => 'begin']);
$shown = fn (): array => (new ReflectionMethod(Backups\ServerController::class, 'run'))->invoke(app(Backups\ServerController::class), $run->fresh());
$is('nothing to say at first', null, $shown()['retry'] ?? null);
(new ReflectionMethod(Backups\Worker::class, 'stumble'))->invoke(new Backups\Worker($run), new Backups\Refusal('node'));
$said = $shown();
$is('still running', 'running', $said['status']);
$is('the second of three tries, and why', [2, 3, Backups\Refusal::words('node')], [$said['retry']['try'] ?? null, $said['retry']['of'] ?? null, $said['retry']['message'] ?? null]);
Illuminate\Support\Facades\DB::rollBack();
echo "$asked asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
