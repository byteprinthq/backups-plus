<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * One backup that exists.
 *
 * @property int $id
 * @property string $uuid the server it belongs to now
 * @property string $host the server whose files it holds
 * @property int $place_id
 * @property int $part_id
 * @property string $snapshot
 * @property string $kind plan, hand or safety
 * @property string|null $note
 * @property string|null $person
 * @property int $files
 * @property int $size
 * @property int $added
 * @property list<array{name: string, file: string, sum: string, size: int}>|null $databases
 * @property bool $whole nothing that belongs into it is missing
 * @property array{files: list<string>, count: int, databases: array<string, string>}|null $lacks
 * @property list<string>|null $skipped
 * @property list<string>|null $remarks
 * @property bool $locked
 * @property bool $found
 * @property CarbonImmutable $made_at
 * @property int|null $second_place_id
 * @property int|null $second_part_id
 * @property string|null $second_snapshot
 * @property string|null $second_code
 * @property CarbonImmutable|null $missing_at
 */
final class Saved extends Model
{
    public $timestamps = false;

    protected $table = 'bakplus_backups';

    protected $guarded = [];

    protected $casts = ['databases' => 'array', 'whole' => 'boolean', 'lacks' => 'array', 'skipped' => 'array', 'remarks' => 'array', 'locked' => 'boolean', 'found' => 'boolean', 'made_at' => 'immutable_datetime', 'missing_at' => 'immutable_datetime', 'files' => 'integer', 'size' => 'integer', 'added' => 'integer'];

    /** Backups that lie at a place, first or second. */
    public static function at(Place $place): \Illuminate\Database\Eloquent\Builder
    {
        return self::query()->where(fn ($either) => $either->where('place_id', $place->id)->orWhere(fn ($copy) => $copy->where('second_place_id', $place->id)->whereNotNull('second_snapshot')));
    }

    /** Its name at a part where it lies. */
    public function idAt(Part $part): string
    {
        return $this->part_id === $part->id ? $this->snapshot : (string) $this->second_snapshot;
    }

    /**
     * Where it is taken from: its place, or the second one. With a server only what can be reached from that server's node.
     *
     * @return array{part: Part, snapshot: string}
     */
    public function source(?Server $server, bool $second = false): array
    {
        $first = Part::query()->find($this->part_id);
        $reach = fn (?Part $part): bool => $part !== null && ($server === null ? $part->worker() !== null : ! $part->place()->isLocal() || $part->node_id === $server->node_id);
        if (! $second && $this->missing_at === null && $reach($first)) {
            return ['part' => $first, 'snapshot' => $this->snapshot];
        }
        $other = $this->second_snapshot === null ? null : Part::query()->find($this->second_part_id);
        if ($reach($other)) {
            return ['part' => $other, 'snapshot' => $this->second_snapshot];
        }
        throw new Refusal(match (true) {
            $first === null => 'place_gone',
            $this->missing_at !== null => 'missing_there',
            $server === null => 'node_gone',
            default => 'other_node',
        });
    }

    /** Its second copy becomes the first one, when the first place goes. */
    public function promote(): void
    {
        $this->update([
            'place_id' => $this->second_place_id, 'part_id' => $this->second_part_id, 'snapshot' => $this->second_snapshot, 'missing_at' => null,
            // Files the copy lacks are not named anywhere, but it is not as good as the first one was.
            'whole' => $this->whole && $this->second_code === null,
            'second_place_id' => null, 'second_part_id' => null, 'second_snapshot' => null, 'second_code' => null,
        ]);
    }

    /**
     * What the backup itself carries, so that it is understood without this panel, too. Of a database enough to bring it back when only the
     * storage is left: the sum says that the file is the one that was written.
     *
     * @param  list<array<string, mixed>>  $databases
     * @return list<string>
     */
    public static function tags(Server $server, string $kind, ?string $note, ?string $person, array $databases = []): array
    {
        $tag = fn (string $name, ?string $text): ?string => ($text = trim(mb_strcut((string) preg_replace('/[\p{C},]+/u', ' ', (string) $text), 0, 88))) === '' ? null : "$name:$text";

        return array_values(array_filter(['byteprint', $tag('kind', $kind), $tag('server', $server->name), $tag('note', $note), $tag('by', $person), $databases !== [] ? 'databases:'.count($databases) : null,
            ...array_map(fn (array $one): string => "db:{$one['name']}:".substr($one['sum'], 0, 32).":{$one['bytes']}", $databases)]));
    }

    /** What is written onto it later: a person locked it, or something is missing in it. @return array{add: list<string>, remove: list<string>} */
    public function marks(): array
    {
        $marks = ['locked' => $this->locked, 'incomplete' => ! $this->whole];

        return ['add' => array_keys(array_filter($marks)), 'remove' => array_keys(array_filter($marks, fn (bool $on): bool => ! $on))];
    }

    /** @param list<string> $tags @return array{kind: string, note: string|null, person: string|null, server: string|null, databases: int, held: list<array<string, mixed>>, locked: bool, incomplete: bool} */
    public static function fromTags(array $tags): array
    {
        $read = ['kind' => 'hand', 'note' => null, 'person' => null, 'server' => null];
        $held = [];
        foreach ($tags as $tag) {
            [$name, $text] = explode(':', (string) $tag, 2) + ['', ''];
            $name = $name === 'by' ? 'person' : $name;
            if ($name === 'kind' ? in_array($text, ['plan', 'hand', 'safety'], true) : array_key_exists($name, $read)) {
                $read[$name] = mb_substr($text, 0, 200);
            } elseif ($name === 'db' && preg_match('/^([^:\/]{1,64}):([0-9a-f]{32}):(\d{1,15})$/', $text, $parts) === 1) {
                $held[] = ['name' => $parts[1], 'file' => Dumps::fileOf($parts[1]), 'sum' => $parts[2], 'bytes' => (int) $parts[3]];
            } elseif ($name === 'databases') {
                $databases = (int) $text;
            }
        }

        return $read + ['databases' => $databases ?? 0, 'held' => $held, 'locked' => in_array('locked', $tags, true), 'incomplete' => in_array('incomplete', $tags, true)];
    }

    /**
     * The list of a part and ours are made one: lost ones are marked, unknown ones are taken in. Nobody knows here what a person wanted
     * with those, so they are locked until one decides.
     *
     * @param  list<array<string, mixed>>  $there
     */
    public static function compare(string $uuid, string $host, Part $part, array $there): int
    {
        $known = self::query()->where(['host' => $host, 'part_id' => $part->id])->get()->keyBy('snapshot');
        $here = [];
        $new = 0;
        foreach ($there as $one) {
            $here[$one['id']] = true;
            $saved = $known->get($one['id']);
            if ($saved !== null) {
                if ($saved->missing_at !== null) {
                    $saved->update(['missing_at' => null]);
                }

                continue;
            }
            // The same backup at its second place is not another one.
            if (self::query()->where('second_part_id', $part->id)->where('second_snapshot', $one['id'])->exists()) {
                continue;
            }
            $about = self::fromTags($one['tags'] ?? []);
            self::query()->createOrFirst(['part_id' => $part->id, 'snapshot' => $one['id']], [
                'uuid' => $uuid, 'host' => $host, 'place_id' => $part->place_id, 'kind' => $about['kind'], 'note' => $about['note'], 'person' => $about['person'],
                'files' => (int) ($one['files'] ?? 0), 'size' => (int) ($one['size'] ?? 0), 'added' => (int) ($one['added'] ?? 0), 'made_at' => CarbonImmutable::parse($one['time'])->setTimezone(config('app.timezone')),
                'whole' => ! $about['incomplete'], 'databases' => $about['held'] ?: null, 'remarks' => $about['databases'] > count($about['held']) ? ['databases_inside'] : null, 'locked' => true, 'found' => ! $about['locked'],
            ]);
            $new++;
        }
        foreach ($known as $snapshot => $saved) {
            if (! isset($here[$snapshot]) && $saved->missing_at === null && $saved->made_at < CarbonImmutable::now()->subMinutes(5)) {
                $saved->update(['missing_at' => CarbonImmutable::now()]);
            }
        }

        return $new;
    }
}
