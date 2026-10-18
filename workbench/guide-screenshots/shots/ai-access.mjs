// Screenshots for guide/en/ai-access.md (and guide/id/ai-access.md).
// ai-access-new-token creates a token "Claude on my laptop" and revokes it
// again after the shot; the seeded tokens are left alone.

const card = (title) => `main [data-slot="card"]:has([data-slot="card-title"]:text-is("${title}"))`;

export default [
    {
        // "Create a token": steps 2 and 3.
        name: 'ai-access-create-token',
        url: '/cms/ai-access',
        viewport: { width: 1280, height: 1100 },
        before: async (page, h) => {
            await h.fill('#token-name', 'Claude on my laptop');
        },
        mark: [
            { selector: '#token-name', label: '2' },
            { selector: 'main button:has-text("Create token")', label: '3' },
        ],
        clip: card('Your tokens'),
    },
    {
        // "Create a token": the Your new token window, Copy (step 4) and I've copied it (step 5).
        name: 'ai-access-new-token',
        url: '/cms/ai-access',
        before: async (page, h) => {
            await h.fill('#token-name', 'Claude on my laptop');
            await h.click('main button:has-text("Create token")');
            const token = page.locator('[role=dialog] input[aria-label="New token"]');
            await token.waitFor();
            // It is selected on opening: show it plainly.
            await token.evaluate((input) => { input.setSelectionRange(0, 0); input.blur(); });
        },
        after: async (page, h) => {
            const dialog = page.locator('[role=dialog] button:has-text("copied it")');
            if (await dialog.count()) {
                await h.click('[role=dialog] button:has-text("copied it")');
            }
            page.once('dialog', (confirm) => confirm.accept());
            await h.click('main button[aria-label="Revoke Claude on my laptop"]');
            await page.locator('main button[aria-label="Revoke Claude on my laptop"]').waitFor({ state: 'detached' });
        },
        mark: [
            { selector: '[role=dialog] button:text-is("Copy")', label: '4' },
            { selector: '[role=dialog] button:has-text("copied it")', label: '5' },
        ],
        clip: '[role=dialog]',
    },
    {
        // "Add the site to your agent": the Connect an agent card.
        name: 'ai-access-connect',
        url: '/cms/ai-access',
        viewport: { width: 1280, height: 1100 },
        clip: card('Connect an agent'),
    },
    {
        // "Revoking a token": the bin on a token's row (step 1; not revoked).
        name: 'ai-access-revoke',
        url: '/cms/ai-access',
        viewport: { width: 1280, height: 1100 },
        mark: [{ selector: 'main button[aria-label="Revoke Cursor on office PC"]', label: '1' }],
        clip: card('Your tokens'),
    },
];
