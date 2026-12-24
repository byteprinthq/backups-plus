<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/**
 * A place backups are saved at: a folder on the node, S3 or a machine with SFTP.
 *
 * @property int $id
 * @property string $name
 * @property string $kind local, s3 or sftp
 * @property array<string, mixed> $config
 * @property list<int>|null $nodes
 * @property list<int>|null $eggs
 * @property int|null $second_id
 * @property int $sort
 * @property bool $active
 * @property bool $key_kept
 */
final class Place extends Model
{
    /** What the program says when a storage does not give a backup now, whatever the reason: another one with the same backup may. */
    public const array GONE = ['store', 'store_keys', 'store_busy', 'no_store', 'no_connection', 'address_unknown', 'address_private', 'too_slow', 'wrong_key', 'sign_in', 'key', 'putty_key',
        'host_unknown', 'host_changed', 'no_sftp', 'certificate', 'not_found', 'damaged'];

    /** What never leaves the panel again. */
    public const array SECRET = ['key', 'secret', 'password', 'passphrase', 'encryption', 'dumps'];

    protected $table = 'bakplus_places';

    protected $guarded = [];

    protected $hidden = ['config'];

    protected $casts = ['config' => 'encrypted:array', 'nodes' => 'array', 'eggs' => 'array', 'active' => 'boolean', 'key_kept' => 'boolean'];

    /** Where a server saves: the first place in the list that is meant for its node and egg. @param Collection<int, self>|null $places all of them, when many servers are asked about */
    public static function of(Server $server, ?Collection $places = null): ?self
    {
        return ($places ?? self::all())->sortBy(['sort', 'id'])->first(fn (self $place): bool => $place->takes($server));
    }

    public function takes(Server $server): bool
    {
        return $this->active
            && ($this->nodes === null || $this->nodes === [] || in_array($server->node_id, $this->nodes, true))
            && ($this->eggs === null || $this->eggs === [] || in_array($server->egg_id, $this->eggs, true));
    }

    public function second(): ?self
    {
        return $this->second_id === null ? null : self::query()->where('active', true)->find($this->second_id);
    }

    /** A folder of the node exists on every node separately. */
    public function isLocal(): bool
    {
        return $this->kind === 'local';
    }

    /**
     * One of its parts, as the program on the node wants it. The key of the part is made from the key of the place and cannot be turned
     * back into it: whoever has one part's key has nothing of the others.
     *
     * @return array<string, mixed>
     */
    public function address(int $number): array
    {
        $is = $this->config;

        return ['password' => $this->keyOf($number), 'store' => match ($this->kind) {
            'local' => ['kind' => 'local', 'name' => $this->folderOf($number)],
            's3' => ['kind' => 's3', 'address' => $this->folderOf($number), 'region' => $is['region'] ?? '', 'key' => $is['key'], 'secret' => $is['secret'], 'in_path' => (bool) ($is['in_path'] ?? true)],
            default => ['kind' => 'sftp', 'folder' => $this->folderOf($number), 'login' => array_filter([
                'host' => $is['host'], 'port' => (int) $is['port'], 'user' => $is['user'], 'password' => $is['password'] ?? null, 'key' => $is['key'] ?? null,
                'passphrase' => $is['passphrase'] ?? null, 'host_key' => $is['host_key'] ?? null,
            ], fn (mixed $value): bool => $value !== null && $value !== '')],
        }];
    }

    /** By hand: printf node-1 | openssl dgst -sha256 -hmac "the key of the storage" */
    public function keyOf(int $number): string
    {
        return hash_hmac('sha256', "node-$number", $this->config['encryption']);
    }

    public function folderOf(int $number): string
    {
        return match ($this->kind) {
            'local' => "{$this->config['folder']}-node-$number",
            's3' => rtrim($this->config['address'], '/')."/node-$number",
            default => rtrim($this->config['folder'], '/')."/node-$number",
        };
    }

    /** Everything the owner has to keep, for the day this panel is gone. @return array<string, mixed> */
    public function sheet(): array
    {
        $names = Node::query()->pluck('name', 'id');

        return [
            'name' => $this->name, 'kind' => $this->kind, 'key' => $this->config['encryption'], 'databases' => Dumps::key(),
            'parts' => Part::query()->where('place_id', $this->id)->orderBy('number')->get()->map(fn (Part $part): array => ['number' => $part->number, 'node' => $names->get($part->node_id), 'folder' => $this->folderOf($part->number), 'key' => $this->keyOf($part->number)])->all(),
        ];
    }

    /** What people may see of it. @return array<string, mixed> */
    public function open(): array
    {
        return array_diff_key($this->config, array_flip(self::SECRET));
    }

    /** Easy to write down: no letters that look alike. 40 letters out of 31 are 198 bits. */
    public static function newKey(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyz23456789';
        $key = '';
        for ($n = 0; $n < 40; $n++) {
            $key .= ($n > 0 && $n % 5 === 0 ? '-' : '').$letters[random_int(0, 30)];
        }

        return $key;
    }
}
