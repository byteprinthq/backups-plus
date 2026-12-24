import { http, queryClient } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export interface Plan {
    kind: 'off' | 'hours' | 'daily' | 'weekly';
    every?: number;
    at?: string;
    days?: number[];
    zone: string;
}
export interface Keep {
    days: number;
    weeks: number;
    months: number;
    hand: boolean;
}
export interface Backup {
    id: number;
    at: string;
    kind: 'plan' | 'hand' | 'safety';
    note: string | null;
    by: string | null;
    files: number;
    size: number;
    added: number;
    databases: string[];
    incomplete: boolean;
    /** What is not in it although it should be. */
    lacks: { files: string[]; count: number; databases: { name: string; why: string }[] } | null;
    skipped: string[];
    /** Found again at its storage: locked until a person decides. */
    found: boolean;
    remarks: string[];
    locked: boolean;
    leaving: boolean;
    missing: boolean;
    place: string | null;
    away: boolean;
    second: { name: string | null; there: boolean; message: string | null } | null;
    other: boolean;
}
export interface Run {
    id: number;
    kind: 'backup' | 'restore' | 'download' | 'forget' | 'mark';
    status: 'waiting' | 'running' | 'done' | 'failed' | 'stopped';
    step: string;
    percent: number | null;
    now: string | null;
    stopping: boolean;
    message: string | null;
    /** A step did not work and is tried again. */
    retry: { try: number; of: number; message: string } | null;
    remarks: string[];
    /** Files that would be lost for good, so nothing was changed yet. */
    not_held: { files: string[]; count: number; hidden: number; unseen: number } | null;
    not_back: string[];
    safety_at: string | null;
    note: string | null;
    to: string | null;
    name: string | null;
    made: string | null;
    how: How | null;
    count: number | null;
    result: { files?: number; size?: number; same?: number; deleted?: number };
    user: number | null;
    started: string;
    ended: string | null;
}
export type How = 'beside' | 'over' | 'newer' | 'exact';
export type May = Record<'panel' | 'files' | 'make' | 'restore' | 'exact' | 'stop' | 'start' | 'databases' | 'delete' | 'download' | 'plan', boolean>;
export interface Overview {
    trouble: { code: string; message: string } | null;
    place: { name: string; kind: string; second: { name: string } | null } | null;
    node: string;
    care: { plan: Plan | null; keep: Keep; ignored: string | null; databases: boolean; next_at: string | null; rules_from: string | null; goes: number[]; good_at: string | null; failures: number; failed: string | null; late: boolean };
    limits: { count: number; space: number; hours: number };
    space: number;
    full: string | null;
    count: number;
    found: number;
    databases: number;
    game: boolean;
    backups: Backup[];
    runs: Run[];
    may: May;
}
export interface Item {
    name: string;
    kind: 'folder' | 'file' | 'other';
    size: number;
    modified: string | number | null;
}
export interface Listing {
    items: Item[];
    more: boolean;
    second: boolean;
}
export interface Changes {
    old: number;
    new: number;
    changes: [string, 'added' | 'removed' | 'changed'][];
    added: number;
    removed: number;
    changed: number;
    more: boolean;
}
export interface Going {
    id: number;
    at: string;
    note: string | null;
}
export interface Preview {
    next: string[];
    /** When new rules begin to count. */
    from: string;
    backups: { id: number; at: string; note: string | null; why: string[] | null; gone: string | null }[];
}
export interface Wish {
    paths: string[];
    how: How;
    stop: boolean;
    start: boolean;
    safety: boolean;
    databases: string[];
    second: boolean;
    server: string | null;
}

export const address = (uuid: string) => `/api/client/servers/${uuid}/extensions/backups-plus`;
export const isBusy = (run: Run) => run.status === 'waiting' || run.status === 'running';

export const useOverview = (uuid: string) =>
    useQuery({
        queryKey: ['backups-plus', uuid, 'all'],
        queryFn: async () => (await http.get<Overview>(address(uuid))).data,
        refetchInterval: (query) => (query.state.data?.runs.some(isBusy) ? 2000 : 30_000),
    });

export const refresh = (uuid: string) => queryClient.invalidateQueries({ queryKey: ['backups-plus', uuid, 'all'] });

export const useListing = (uuid: string, backup: number, folder: string) =>
    useQuery({
        queryKey: ['backups-plus', uuid, 'files', backup, folder],
        queryFn: async () => (await http.get<Listing>(`${address(uuid)}/${backup}/files`, { params: { folder }, timeout: 65_000 })).data,
        // What lies in a backup never changes.
        staleTime: Infinity,
        retry: false,
    });

/** Why nothing can be brought back to this server yet, or nothing. */
export const useReady = (uuid: string, server: string | null) =>
    useQuery({
        queryKey: ['backups-plus', uuid, 'ready', server],
        queryFn: async () => (await http.get<{ message: string | null }>(`${address(uuid)}/ready`, { params: { server: server ?? undefined }, timeout: 30_000 })).data.message,
        staleTime: 5000,
        retry: false,
    });

export const useChanges = (uuid: string, one: number, other: number | null) =>
    useQuery({
        queryKey: ['backups-plus', uuid, 'changes', one, other],
        queryFn: async () => (await http.get<Changes>(`${address(uuid)}/${one}/compare`, { params: { with: other }, timeout: 65_000 })).data,
        enabled: other !== null,
        staleTime: Infinity,
        retry: false,
    });
