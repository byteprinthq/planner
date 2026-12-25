import { http, httpErrorToHuman } from '@pterodactyl/sdk';
import { createContext, useContext } from 'react';
import type { Say } from './words';

export type Does = 'other' | 'message' | 'command' | 'start' | 'stop' | 'restart' | 'backup' | 'update' | 'wipe' | 'work';
export type At = { zone: string } & (
    | { kind: 'daily'; times: string[] }
    | { kind: 'weekly'; days: number[]; times: string[] }
    | { kind: 'monthly'; day: number; times: string[] }
    | { kind: 'minutes'; every: number }
    | { kind: 'hours'; every: number; minute: number }
    | { kind: 'cron'; cron: string }
);
/** Moments are seconds since 1970 everywhere. */
export interface Series { from: string; server: number; name: string | null; does: Does; steps: Does[]; length: number; page: string | null }
export interface Side { key: string; mark: number; does: Does; at: number; until: number; name: string | null; from: string; page: string | null }
export interface Proposal { key: string; time?: string; at?: number; was?: number; step?: number; wait?: number }
export interface Conflict { server: number; first: Side; second: Side; times: number; proposal: Proposal | null; server_name?: string; server_id?: string }
export type RunStatus = 'running' | 'done' | 'failed' | 'stopped' | 'skipped';
export interface RunStep { does: string; say: string; at: number; may_fail?: boolean; note?: string; done?: number | null; good?: boolean | null; bytes?: number }
export interface Run { id: number; schedule: number | null; name: string; hand: boolean; status: RunStatus; note: string | null; detail: string | null; steps: RunStep[]; at: number; end: number | null }
export interface Month { now: number; panel: string; series: Record<string, Series>; times: [string, number, 0 | 1 | 2][]; held: { until: number | null; title: string } | null; often: (Series & { key: string; when: At | null; next: number | null })[]; ran: Run[]; conflicts: Conflict[] }
export interface Task { id?: number; action: 'command' | 'power' | 'backup'; payload: string; time_offset: number; continue_on_failure: boolean }
export interface Schedule { id: number; name: string; on: boolean; online: boolean; at: At; cron: string; next: number | null; then: number[]; skipped: number[]; last: number | null; busy: boolean; trouble: 'stuck' | 'late' | 'empty' | null; tasks: Task[]; mark: string; went?: RunStatus | null }
export type StepType = 'command' | 'backup' | 'stop' | 'start' | 'restart' | 'check' | 'wait' | 'hold';
export interface Step { type: StepType; text?: string; minutes?: number; hidden?: boolean }
export interface Tells { console: boolean; minutes: number[]; text: string; with: string | null; people: boolean; news: boolean; hidden?: boolean }
export type WorkStatus = 'planned' | 'running' | 'held' | 'stopping' | 'done' | 'cancelled';
export interface Part { id: number; status: 'ready' | 'busy' | 'held' | 'done' | 'out'; note: string | null; back: boolean; off: boolean; server?: number; name?: string; node?: number; step?: number; since?: number | null; log?: { does: string; at: number; took?: number; good?: boolean; note?: string }[] }
export interface Work {
    id: number; title: string; about: string; zone: string; start: number; minutes: number; status: WorkStatus; note: string | null; began: number | null; ended: number | null; all: boolean;
    by?: string; mark?: string; told?: { minutes: number[]; news: boolean }; tell?: Tells; steps?: Step[]; pace?: 'together' | 'each'; at_once?: number; quiet?: boolean;
    part?: Part | null; server_name?: string | null; counts?: Partial<Record<Part['status'], number>>; page?: number; pages?: number; parts?: Part[]; servers?: number[]; silent?: number;
}
export interface About { zone: string; now: number; rights: string[]; works: number; links: boolean; days: number; tasks: number; backups: boolean; say: string | null; automation: boolean }
export interface OwnerAbout { zone: string; now: number; steers: boolean; full: number; links: boolean; news: boolean; nodes: { id: number; name: string; servers: number }[] }

/** Where the questions go: the routes of one server, or those of the administrators. */
export const Place = createContext({ at: '', id: '' });
const long = { timeout: 45_000 };

/** A page of HTML with a 200 (a proxy, a maintenance page) is not an answer, and would break the page that reads it. */
function answer<T>({ data }: { data: T }): T {
    if (typeof data === 'string' && data !== '') throw new Error('Not an answer');
    return data;
}

export function useApi() {
    const { at, id } = useContext(Place);
    return {
        /** The short id of the server; empty for administrators. */
        id,
        key: (...rest: unknown[]) => ['planner', at, ...rest],
        get: async <T,>(path: string, params?: object) => answer(await http.get<T>(at + path, { ...long, params })),
        post: async <T = unknown,>(path: string, body: object = {}) => answer(await http.post<T>(at + path, body, long)),
        put: async <T = unknown,>(path: string, body: object) => answer(await http.put<T>(at + path, body, long)),
        remove: async <T = unknown,>(path: string) => answer(await http.delete<T>(at + path, long)),
    };
}

type Stop = { stop?: string; about?: Record<string, string | number> };

/** Our own answers carry a word when something cannot be done; the languages have a sentence for each. */
export const stopOf = (error: unknown): Stop => (error as { response?: { data?: Stop } } | null)?.response?.data ?? {};

export function problem(t: Say, error: unknown): string {
    const { stop, about = {} } = stopOf(error);
    if (typeof stop === 'string') return t(`stops.${stop}`, { name: '', title: '', right: '', least: '', most: '', ...about });
    // What the panel says itself is kept. A proxy's error page, a broken line and "Too Many Attempts." are no sentences for people.
    const status = (error as { response?: { status?: number } } | null)?.response?.status;
    if (status === 429) return t('too_many');
    return status && status < 500 ? httpErrorToHuman(error) : t('no_answer');
}
