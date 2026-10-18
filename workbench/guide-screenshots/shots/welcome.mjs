// Screenshots for guide/en/welcome.md (and guide/id/welcome.md).

const sidebar = '[data-sidebar="sidebar"]';
const group = (label) => `${sidebar} [data-sidebar="group"]:has([data-sidebar="group-label"]:text-is("${label}"))`;

/**
 * Two-factor login is a site-wide setting (Settings → Security). The admin
 * turns it on in a browser of its own just for the two-factor shot, and
 * off again right after it (also when the shot fails). That browser stays
 * signed in in between: with two-factor on, nobody could log in to undo it.
 */
let admin = null;

async function twoFactor(page, on) {
    const base = new URL(page.url()).origin;
    if (!admin) {
        admin = await (await page.context().browser().newContext()).newPage();
        await admin.goto(`${base}/cms/login`);
        await admin.fill('input[type=email]', 'admin@example.com');
        await admin.fill('input[type=password]', 'password');
        await Promise.all([admin.waitForURL((url) => !url.pathname.endsWith('/login')), admin.click('button[type=submit]')]);
        if (admin.url().endsWith('/login/code')) {
            throw new Error('Two-factor login is on: turn it off with php vendor/bin/testbench sunrice:two-factor off');
        }
    }
    try {
        await admin.goto(`${base}/cms/settings`);
        const toggle = admin.locator('main label:has-text("Two-factor login") [role=switch]').first();
        if ((await toggle.getAttribute('aria-checked')) !== String(on)) {
            await toggle.click();
            await Promise.all([
                admin.waitForResponse((r) => r.request().method() !== 'GET' && r.url().includes('/cms/settings')),
                admin.locator('main button[type=submit]:has-text("Save settings")').last().click(),
            ]);
            await admin.waitForLoadState('networkidle');
        }
    } finally {
        if (!on) {
            await admin.context().close();
            admin = null;
        }
    }
}

export default [
    {
        // "Signing in", steps 1-4 (nothing is submitted).
        name: 'welcome-login',
        url: '/cms/login',
        as: null,
        before: async (page, h) => {
            await h.fill('input[type=email]', 'sari@kopikita.studio');
            await h.fill('input[type=password]', 'password');
        },
        mark: [
            { selector: 'h1', label: '1' },
            { selector: 'input[type=email]', label: '2' },
            { selector: 'input[type=password]', label: '2' },
            { selector: 'div:has(> #remember)', label: '3' },
            { selector: 'button[type=submit]', label: '4' },
        ],
        clip: ['h1', 'button[type=submit]'],
        padding: 32,
    },
    {
        // "Two-factor login code", steps 1-3: Sari logs in while two-factor
        // login is on (the code goes to the mail log; nothing is verified).
        name: 'welcome-two-factor',
        url: '/cms/login',
        as: null,
        before: async (page, h) => {
            await twoFactor(page, true);
            await h.fill('input[type=email]', 'sari@kopikita.studio');
            await h.fill('input[type=password]', 'password');
            await Promise.all([page.waitForURL((url) => url.pathname.endsWith('/login/code')), page.click('button[type=submit]')]);
            await h.waitIdle();
            await h.fill('#code', '482915');
            await page.locator('#code').blur();
        },
        after: async (page) => {
            await twoFactor(page, false);
        },
        mark: [
            { selector: 'p:has-text("We sent a 6-digit code")', label: '1' },
            { selector: '#code', label: '2' },
            { selector: 'button[type=submit]', label: '3' },
        ],
        clip: ['h1', 'a:has-text("Back to log in")'],
        padding: 32,
    },
    {
        // "Forgot your password", step 2 (nothing is sent).
        name: 'welcome-forgot-password',
        url: '/cms/forgot-password',
        as: null,
        before: async (page, h) => {
            await h.fill('input[type=email]', 'sari@kopikita.studio');
        },
        mark: [
            { selector: 'input[type=email]', label: '2' },
            { selector: 'button[type=submit]', label: '2' },
        ],
        clip: ['h1', 'button[type=submit]'],
        padding: 32,
    },
    {
        // "The dashboard".
        name: 'welcome-dashboard',
        url: '/cms',
    },
    {
        // "The sidebar": the four groups, numbered as in the guide.
        name: 'welcome-sidebar',
        url: '/cms',
        // Tall enough for the whole sidebar.
        viewport: { width: 1280, height: 1400 },
        mark: [
            { selector: group('Content'), label: '1' },
            { selector: group('Taxonomies'), label: '2' },
            { selector: group('Structure'), label: '3' },
            { selector: group('Manage'), label: '4' },
        ],
        // The logo and the groups (not the empty space above the user menu).
        clip: [`${sidebar} [data-sidebar="header"]`, group('Manage')],
    },
    {
        // "Breadcrumbs": the trail in the header, and the back arrow.
        name: 'welcome-breadcrumbs',
        url: '/cms/collections/articles/entries/12/edit',
        mark: ['[data-slot="breadcrumb"]', 'main a[aria-label^="Back to"]'],
        clip: ['[data-slot="sidebar-trigger"]', 'main h1'],
    },
    {
        // "The user menu", opened from the bottom of the sidebar.
        name: 'welcome-user-menu',
        url: '/cms',
        before: async (page, h) => {
            await h.click('[data-sidebar="footer"] button');
        },
        clip: ['[data-sidebar="footer"]', '[data-slot="dropdown-menu-content"]'],
    },
];
