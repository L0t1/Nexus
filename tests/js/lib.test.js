import { describe, it, expect, vi, afterEach } from 'vitest';
import { formatMoney } from '@/lib/money.js';
import { requestJson } from '@/lib/http.js';

describe('formatMoney', () => {
    it('shows two decimals in the given currency', () => {
        expect(formatMoney(12.5, 'EUR')).toMatch(/12[.,]50/);
        expect(formatMoney(12.5, 'EUR')).toContain('€');
        expect(formatMoney(3, 'USD')).toContain('$');
    });

    it('treats empty amounts as zero', () => {
        expect(formatMoney(null, 'EUR')).toMatch(/0[.,]00/);
        expect(formatMoney(undefined, 'EUR')).toMatch(/0[.,]00/);
    });

    it('falls back to the code when the currency is not valid', () => {
        expect(formatMoney(4, 'NOT-A-CURRENCY')).toBe('4.00 NOT-A-CURRENCY');
    });
});

describe('requestJson', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
    });

    it('sends JSON with the CSRF token from the cookie', async () => {
        document.cookie = `XSRF-TOKEN=${encodeURIComponent('tok=en')}`;
        const fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({ ok: 1 }), { status: 200 }));
        vi.stubGlobal('fetch', fetch);

        await expect(requestJson('/x', { method: 'POST', body: { a: 1 } })).resolves.toEqual({ ok: 1 });

        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('/x');
        expect(init.method).toBe('POST');
        expect(init.body).toBe('{"a":1}');
        expect(init.headers['X-XSRF-TOKEN']).toBe('tok=en');
        expect(init.headers['Content-Type']).toBe('application/json');
        expect(init.credentials).toBe('same-origin');
    });

    it("throws the server's message on an error status", async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ message: 'No AI credits left this month.' }), { status: 422 })));

        await expect(requestJson('/x', { method: 'POST' })).rejects.toThrow('No AI credits left this month.');
    });

    it('still throws when the error has no JSON body', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<html>', { status: 500 })));

        await expect(requestJson('/x')).rejects.toThrow('Request failed (500)');
    });
});
