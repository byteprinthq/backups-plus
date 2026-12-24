<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Database\Eloquent\Collection;
use Pterodactyl\Models\User;

/** Takes backups away: those no rule keeps, and those a person chose. */
final class Tidy
{
    /** What the rules let go, and the oldest of the plan while a server needs more space than it may. Not while new rules rest. */
    public static function rules(Care $care): void
    {
        if ($care->rulesRest()) {
            return;
        }
        $sorted = $care->sort();
        $go = array_keys($sorted['go']);
        $limit = $care->limit('space') * 1024 * 1024;
        if ($limit > 0 && ($over = $care->space() - $limit) > 0) {
            $free = Saved::query()->whereIn('id', $go)->sum('added');
            foreach (Saved::query()->whereIn('id', array_keys($sorted['stay']))->where('kind', 'plan')->where('locked', false)->orderBy('whole')->orderBy('made_at')->get() as $saved) {
                if ($free >= $over) {
                    break;
                }
                if (! in_array('newest', $sorted['stay'][$saved->id], true)) {
                    $go[] = $saved->id;
                    $free += $saved->added;
                }
            }
        }
        if ($go !== []) {
            self::forget(Saved::query()->whereIn('id', $go)->where('locked', false)->get(), $care->node_id);
        }
    }

    /** The morning new rules begin to count has come: those go that were shown to the person, as far as the rules still let them go. */
    public static function settle(Care $care): void
    {
        $go = array_intersect($care->goes ?? [], array_keys($care->sort()['go']));
        $care->update(['rules_from' => null, 'goes' => null]);
        self::forget(Saved::query()->where('uuid', $care->uuid)->whereIn('id', $go)->where('locked', false)->get(), $care->node_id);
    }

    /** @param Collection<int, Saved> $backups */
    public static function forget(Collection $backups, int $node, ?User $user = null): ?Run
    {
        $backups = $backups->whereNotIn('id', self::leaving());
        $first = $backups->first();
        if ($first === null) {
            return null;
        }
        $node = Part::query()->find($first->part_id)?->worker()->id ?? $node;

        return Run::add('forget', $first->uuid, $node, ['ids' => $backups->pluck('id')->all(), 'count' => $backups->count()], $user, $first->place_id);
    }

    /** @return list<int> backups that are on their way out */
    public static function leaving(?string $uuid = null): array
    {
        return Run::query()->where('kind', 'forget')->when($uuid, fn ($query, string $uuid) => $query->where('uuid', $uuid))->whereIn('status', Run::BUSY)->get()->flatMap(fn (Run $run): array => $run->data['ids'])->unique()->values()->all();
    }
}
