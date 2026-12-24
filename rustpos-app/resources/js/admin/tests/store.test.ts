/** The runtime's promises: one request at a time, nothing typed is lost, an old page is noticed. */
import { describe, expect, test } from 'vite-plus/test';
import { evaluate } from '../runtime/expressions';
import { notifications } from '../runtime/notifications';
import { ScreenStore, type Host, type Request } from '../runtime/store';
import type { ScreenData } from '../types';

const screen = (data: Record<string, string>): ScreenData => ({
    snapshot: JSON.stringify({ state: { data } }),
    checksum: 'c',
});

/** A server that answers when the test says so. */
function server() {
    const sent: Request[] = [];
    const answers: ((value: { status: number; body: unknown }) => void)[] = [];
    const host: Host = {
        send: (request) => {
            sent.push(request);
            return new Promise((resolve) => answers.push(resolve));
        },
        redirect: () => {},
        download: () => {},
        script: () => {},
        dispatch: () => {},
    };
    const answer = async (status: number, body: unknown) => {
        answers.shift()?.({ status, body });
        await new Promise((resolve) => setTimeout(resolve));
    };
    return { host, sent, answer };
}

const open = (host: Host) => new ScreenStore({ ...screen({ name: '', code: '' }), view: null }, host);
const settle = () => new Promise((resolve) => setTimeout(resolve));

describe('a screen', () => {
    test('sends a change with the next call only, unless the field is live', async () => {
        const { host, sent, answer } = server();
        const store = open(host);
        store.set('data.name', 'Tea');
        await settle();
        expect(sent).toHaveLength(0);
        store.set('data.code', 'T1', 'change');
        await settle();
        expect(sent[0].updates).toEqual({ 'data.name': 'Tea', 'data.code': 'T1' });
        await answer(200, screen({ name: 'Tea', code: 'T1' }));
    });

    test('keeps what is typed while a request runs, and runs requests in turn', async () => {
        const { host, sent, answer } = server();
        const store = open(host);
        void store.call('save');
        void store.call('refresh');
        await settle();
        expect(sent).toHaveLength(1);
        expect(store.snapshot().loading.has('save')).toBe(true);
        store.set('data.name', 'typed');
        await answer(200, screen({ name: 'server', code: 'S' }));
        expect(store.get('data.name')).toBe('typed');
        expect(store.get('data.code')).toBe('S');
        expect(sent[1].updates).toEqual({ 'data.name': 'typed' });
        await answer(200, screen({ name: 'typed', code: 'S' }));
        expect(store.snapshot().loading.size).toBe(0);
    });

    test('leaves its notifications to the page that a redirect loads', async () => {
        const { host, answer } = server();
        const gone: string[] = [];
        const store = open({ ...host, redirect: (url) => gone.push(url) });
        void store.call('create');
        await settle();
        const effects = { redirect: '/admin/tenants', notifications: [{ title: 'Created' }] };
        await answer(200, { ...screen({ name: '', code: '' }), effects });
        expect(gone).toEqual(['/admin/tenants']);
        expect(notifications.get()).toEqual([]);
        expect(sessionStorage.getItem('admin.notifications')).toContain('Created');
    });

    test('says that the page has expired, and then sends nothing', async () => {
        const { host, sent, answer } = server();
        const store = open(host);
        void store.call('save');
        await settle();
        await answer(419, {});
        expect(store.snapshot().expired).toBe(true);
        await store.call('save');
        expect(sent).toHaveLength(1);
    });

    test('keeps the changes of a request that failed', async () => {
        const { host, sent, answer } = server();
        const store = open(host);
        store.set('data.name', 'Tea');
        void store.call('save');
        await settle();
        await answer(500, 'boom');
        expect(store.snapshot().failure).toBe('boom');
        void store.call('save');
        await settle();
        expect(sent[1].updates).toEqual({ 'data.name': 'Tea' });
    });

    test('leaves a screen inside it that the server did not send again', () => {
        const store = open(server().host);
        const child = { type: 'Embedded', key: 'relation-0', lazy: true, screen: screen({}) };
        const page = (node: object) =>
            ({ ...screen({}), view: { type: 'page', content: [node] } }) as unknown as ScreenData;
        store.receive(page(child));
        store.receive(page({ type: 'Embedded', key: 'relation-0', keep: true }));
        expect(store.snapshot().view).toMatchObject({ content: [child] });
    });

    test('lets `$get` and `$set` reach the fields beside a field', () => {
        const store = open(server().host);
        store.set('data.name', 'Tea');
        expect(evaluate("$get('name') === 'Tea'", store, 'data')).toBe(true);
        evaluate("$set('code', 'x')", store, 'data');
        expect(store.get('data.code')).toBe('x');
    });
});
