import { http, queryClient } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Kind = 'local' | 's3' | 'sftp';
export type Config = Record<string, string | number | boolean>;
export interface Place {
    id: number;
    name: string;
    kind: Kind;
    config: Config;
    nodes: number[];
    eggs: number[];
    second_id: number | null;
    active: boolean;
    key_kept: boolean;
    backups: number;
    copies: number;
    added: number;
    checked_at: string | null;
    check: string | null;
    tried_at: string | null;
    try: string | null;
    checking: boolean;
    /** Every node keeps its backups in a part of its own, with a key of its own. */
    parts: { number: number; node: string | null; check: string | null; try: string | null }[];
}
/** Everything the owner has to keep for the day the panel is gone. */
export interface Sheet {
    name: string;
    kind: Kind;
    key: string;
    databases: string;
    parts: { number: number; node: string | null; folder: string; key: string }[];
}
export interface Game {
    eggs: number[];
    before: string[];
    wait: string | null;
    after: string[];
}
export interface Setup {
    places: Place[];
    nodes: { id: number; name: string; trouble: string | null }[];
    eggs: { id: number; name: string }[];
    games: Game[];
    sums: { servers: number; late: number; none: number; gone: number; running: number; waiting: number };
    late_days: number;
    gone_days: number;
}
export type Limits = Record<'count' | 'space' | 'hours', number | null>;
export interface Server {
    uuid: string;
    id: string | null;
    name: string;
    owner: string | null;
    node: string | null;
    place: string | null;
    planned: boolean;
    good_at: string | null;
    late: boolean;
    failures: number;
    failed: string | null;
    gone_at: string | null;
    suspended: boolean;
    count: number;
    locked: number;
    space: number;
    limits: Partial<Limits>;
}
export interface Servers {
    total: number;
    pages: number;
    servers: Server[];
    first: Record<'count' | 'space' | 'hours', number>;
}
export type Show = 'all' | 'trouble' | 'none' | 'gone';
export interface Tested {
    node: string;
    ok: boolean;
    code: string | null;
    message: string | null;
    more: { host_key?: string };
}
export interface Found {
    host: string;
    part: number;
    node_name: string;
    name: string | null;
    count: number;
    at: string;
    known: number;
    owner: string;
    server: string | null;
}

export const base = '/api/admin/extensions/backups-plus';
interface Trial {
    done: boolean;
    left: number;
    of: number;
    slow: boolean;
    status: number;
    body: unknown;
}
/** A question to a storage may take minutes, so the panel asks in the background and this looks how far it is. */
export async function tried<T>(method: 'post' | 'patch', path: string, body: unknown, onStep?: (done: number, of: number, slow: boolean) => void): Promise<T> {
    const { data } = await http[method]<{ trial?: string }>(`${base}${path}`, body);
    // A storage that is switched off is saved without asking it.
    if (!data.trial) return data as T;
    for (;;) {
        await new Promise((next) => setTimeout(next, 700));
        const { data: trial } = await http.get<Trial>(`${base}/trials/${data.trial}`);
        if (!trial.done) {
            onStep?.(trial.of - trial.left + 1, trial.of, trial.slow);
        } else if (trial.status < 400) {
            return trial.body as T;
        } else {
            throw Object.assign(new Error(), { response: { status: trial.status, data: trial.body } });
        }
    }
}

export const useSetup = () =>
    useQuery({ queryKey: ['backups-plus', 'admin', 'setup'], queryFn: async () => (await http.get<Setup>(base, { timeout: 60_000 })).data, refetchInterval: (query) => (query.state.data?.places.some((place) => place.checking) ? 4000 : 60_000) });
export const useServers = (show: Show, search: string, page: number) =>
    useQuery({ queryKey: ['backups-plus', 'admin', 'servers', show, search, page], queryFn: async () => (await http.get<Servers>(`${base}/servers`, { params: { show, search: search || undefined, page } })).data, placeholderData: (before) => before, refetchInterval: 30_000 });
export const refresh = () => queryClient.invalidateQueries({ queryKey: ['backups-plus', 'admin'] });
