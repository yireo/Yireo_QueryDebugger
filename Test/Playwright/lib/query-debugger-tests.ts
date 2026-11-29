import {
    test,
    expect,
    configure,
    withLock,
    startLogCapture,
    openPage,
    uniquePath,
    uniqueMarker,
    getMode,
    LOG_LINE_PATTERN,
} from './query-debugger';

const skipOutsideDeveloperMode = () =>
    test.skip(getMode() !== 'developer', 'The Query Debugger only logs in developer mode');

/**
 * Shared test cases for Luma and Hyva
 */
export function defineQueryDebuggerTests(theme: string) {
    test.afterAll(async function ({request}) {
        await withLock(async () => {
            await request.post('/loki_functional_tests/index/configure?token=' + (process.env.TEST_TOKEN ?? ''), {
                form: {config: JSON.stringify({theme, config: {'dev/query_debugger/enabled': 0, 'dev/query_debugger/max_queries': 500}})},
            });
        });
    });

    test('logs nothing when disabled', async function ({page}) {
        await withLock(async () => {
            await configure(page, theme, {enabled: false});
            const getLines = startLogCapture();

            await openPage(page, uniquePath('catalogsearch/result/?q=' + uniqueMarker()));

            expect(getLines()).toEqual([]);
        });
    });

    test('logs nothing outside developer mode, even when enabled', async function ({page}) {
        test.skip(getMode() === 'developer', 'Only applies outside developer mode');
        await withLock(async () => {
            await configure(page, theme, {enabled: true, maxQueries: 0});
            const getLines = startLogCapture();

            await openPage(page, uniquePath('catalogsearch/result/?q=' + uniqueMarker()));

            expect(getLines()).toEqual([]);
        });
    });

    test('logs every collection query on a single line when enabled', async function ({page}) {
        skipOutsideDeveloperMode();
        await withLock(async () => {
            await configure(page, theme, {enabled: true, maxQueries: 0});
            const getLines = startLogCapture();

            await openPage(page, uniquePath(''));
            await openPage(page, uniquePath('catalogsearch/result/?q=' + uniqueMarker()));

            const lines = getLines();
            expect(lines.length).toBeGreaterThan(0);
            for (const line of lines) {
                expect(line, 'Log line').toMatch(LOG_LINE_PATTERN);
            }
        });
    });

    test('respects the maximum number of queries per request', async function ({page}) {
        skipOutsideDeveloperMode();
        await withLock(async () => {
            await configure(page, theme, {enabled: true, maxQueries: 0});
            let getLines = startLogCapture();
            await openPage(page, uniquePath('catalogsearch/result/?q=' + uniqueMarker()));
            const unlimitedCount = getLines().length;
            expect(unlimitedCount, 'Queries without limit').toBeGreaterThan(3);

            await configure(page, theme, {enabled: true, maxQueries: 3});
            getLines = startLogCapture();
            await openPage(page, uniquePath('catalogsearch/result/?q=' + uniqueMarker()));
            expect(getLines().length, 'Queries with a limit of 3').toBe(3);
        });
    });

    test('writes multi-line SQL on a single log line', async function ({page}) {
        skipOutsideDeveloperMode();
        await withLock(async () => {
            await configure(page, theme, {enabled: true, maxQueries: 0});
            const getLines = startLogCapture();

            await openPage(page, uniquePath(''));
            const response = await page.request.get(uniquePath('/customer/section/load/?sections=last-ordered-items'), {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
            });
            expect(response.status(), 'Status of the customer section request').toBe(200);

            const lines = getLines();
            const limitLines = lines.filter(line => /\sLIMIT \d+/.test(line));
            expect(limitLines.length, 'Log lines with a LIMIT, which Magento renders on a separate line').toBeGreaterThan(0);
            for (const line of lines) {
                expect(line, 'Log line').toMatch(LOG_LINE_PATTERN);
            }
        });
    });
}
