<?php

// The hands of circle.py inside the panel: asks routes as somebody and does what a test needs around them. Reads one JSON list per line.
declare(strict_types=1);

use Backups\Run;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$pass = fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
};
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, $pass);
// A test asks more often in ten minutes than people do.
$app->bind(Illuminate\Routing\Middleware\ThrottleRequests::class, $pass);
$app->bind(Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class, $pass);
$server = fn (string $uuid): Server => Server::query()->where('uuid', $uuid)->firstOrFail();
$does = [
    'ask' => function (?string $who, string $method, string $path, array $body = []) use ($app, $kernel): array {
        $app->forgetScopedInstances();
        $get = $method === 'GET';
        $request = Request::create($path, $method, $get ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $get ? null : json_encode((object) $body));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        if ($who !== null) {
            $app['auth']->guard('web')->setUser(User::query()->where('username', $who)->firstOrFail());
        }
        $answer = $kernel->handle($request);

        return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true)];
    },
    'server' => function (string $name, string $owner, array $taken): string {
        $egg = Egg::query()->where('name', 'Test game')->firstOrFail();

        return app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => User::query()->where('username', $owner)->value('id'), 'egg_id' => $egg->id, 'image' => '~byteprint-bakplus-game:1', 'startup' => 'python /home/container/game.py', 'environment' => [],
            'memory' => 256, 'swap' => 0, 'disk' => 2000, 'io' => 500, 'cpu' => 100, 'database_limit' => 2, 'allocation_limit' => 1, 'backup_limit' => 1, 'allocation_id' => Allocation::query()->whereNull('server_id')->whereNotIn('port', $taken)->whereNotIn('id', Server::query()->whereNotNull('allocation_id')->select('allocation_id'))->inRandomOrder()->value('id')])->uuid;
    },
    'delete' => fn (string $uuid) => app(DeletesServers::class)->delete($server($uuid), true),
    'status' => fn (string $uuid): ?string => $server($uuid)->status,
    'state' => fn (string $uuid): string => (string) (Daemon::server($server($uuid))->details()['state'] ?? '?'),
    'power' => fn (string $uuid, string $what) => Daemon::server($server($uuid))->power($what) && false,
    'put' => fn (string $uuid, string $path, string $text) => Daemon::server($server($uuid))->files()->putContent($path, $text) && false,
    'people' => function (array $names): array {
        foreach ($names as $name) {
            User::query()->where('username', $name)->first() ?? User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'name_first' => 'Bakplus', 'name_last' => 'Test', 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
        }

        return $names;
    },
    'rights' => fn (string $uuid, string $who, array $rights) => Subuser::query()->updateOrCreate(['user_id' => User::query()->where('username', $who)->value('id'), 'server_id' => $server($uuid)->id], ['permissions' => ['websocket.connect', ...$rights]]) && false,
    'away' => fn (string $like) => User::query()->where('username', 'like', $like)->get()->each->delete() && false,
    'run' => fn (int $id): array => Run::query()->findOrFail($id)->only(['id', 'kind', 'status', 'step', 'code', 'detail', 'data', 'tries']),
    'sql' => fn (string $sql, array $with = []) => str_starts_with(strtolower($sql), 'select') ? array_map(fn ($row) => (array) $row, DB::select($sql, $with)) : DB::affectingStatement($sql, $with),
    'php' => fn (string $code) => eval($code),
];
while (($line = fgets(STDIN)) !== false) {
    [$what, $with] = json_decode($line, true) + [1 => []];
    try {
        $out = ['ok' => $does[$what](...$with)];
    } catch (Throwable $trouble) {
        $out = ['trouble' => $trouble::class.': '.mb_substr($trouble->getMessage(), 0, 600).' '.basename($trouble->getFile()).':'.$trouble->getLine()];
    }
    echo "\x01", json_encode($out, JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
}
