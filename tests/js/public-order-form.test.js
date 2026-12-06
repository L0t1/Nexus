import { describe, it, expect, vi, beforeEach } from 'vitest';
import { createApp, nextTick, reactive } from 'vue';

// The page uses Inertia's form helper and <Head>; stand-ins keep the test on
// the page's own behaviour (the cart and the estimate the customer sees).
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    useForm: (data) => reactive({ ...data, errors: {}, processing: false, transform() { return this; }, post: vi.fn(), clearErrors() {} }),
}));

const { default: PublicForm } = await import('@/Pages/OrderForms/Public.vue');
const { useI18n } = await import('@/i18n/index.js');

function mount(props) {
    const el = document.createElement('div');
    document.body.appendChild(el);
    const app = createApp(PublicForm, props);
    const { t, te, locale } = useI18n(); // as resources/js/app.js does
    Object.assign(app.config.globalProperties, { $t: t, $te: te, $locale: locale });
    app.mount(el);
    return el;
}

const props = (overrides = {}) => ({
    form: { title: 'Order', slug: 'shop', shipping_cost: 2, free_shipping_over: 50, payment_methods: ['cod'], ask_email: false, accent_color: '#4f46e5', ...overrides },
    merchant: { name: 'Shop', currency: 'EUR', tax_note: null },
    products: [
        { id: 1, name: 'Cap', price: 10, max: 3, has_variants: false, variants: [] },
        { id: 2, name: 'Hoodie', price: 30, max: 0, has_variants: true, variants: [{ id: 7, name: 'M', price: 32, max: 5 }] },
    ],
});

const plus = (el, i) => el.querySelectorAll('button[aria-label]')[i * 2 + 1];
const totalText = (el) => [...el.querySelectorAll('dt')].find((d) => /total/i.test(d.textContent) && !/sub/i.test(d.textContent))?.nextElementSibling?.textContent ?? '';

describe('public order form', () => {
    beforeEach(() => {
        localStorage.setItem('nexus_locale', 'en');
        document.body.innerHTML = '';
    });

    it('adds shipping until the free-shipping threshold', async () => {
        const el = mount(props());
        plus(el, 0).click();
        await nextTick();
        expect(totalText(el)).toMatch(/12[.,]00/); // 10 + 2 shipping

        plus(el, 1).click(); // hoodie, size M at its own price
        plus(el, 1).click();
        await nextTick();
        expect(totalText(el)).toMatch(/74[.,]00/); // 10 + 64, free shipping over 50
    });

    it('stops at the quantity in stock', async () => {
        const el = mount(props());
        for (let i = 0; i < 5; i++) plus(el, 0).click();
        await nextTick();
        expect(plus(el, 0).disabled).toBe(true);
        expect(totalText(el)).toMatch(/32[.,]00/); // 3 × 10 + 2
    });
});
