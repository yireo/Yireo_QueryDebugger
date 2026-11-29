import {
    test,
    expect,
    configure,
    withLock,
    startLogCapture,
    openPage,
    uniquePath,
    uniqueMarker,
    LOG_LINE_PATTERN,
} from './query-debugger';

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

    test('logs every collection query on a single line when enabled', async function ({page}) {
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

    test('keeps user input with line breaks on a single log line', async function ({page}) {
        await withLock(async () => {
            await configure(page, theme, {enabled: true, maxQueries: 0});
            const first = uniqueMarker();
            const second = uniqueMarker();
            const getLines = startLogCapture();

            const response = await page.request.get(
                uniquePath('/search/ajax/suggest/?q=' + encodeURIComponent(`${first}\n${second}`)),
                {headers: {'X-Requested-With': 'XMLHttpRequest'}}
            );
            expect(response.status()).toBeLessThan(400);

            const lines = getLines();
            const matchingLines = lines.filter(line => line.includes(first) || line.includes(second));
            expect(matchingLines.length, 'Log lines with the search query').toBeGreaterThan(0);
            for (const line of matchingLines) {
                expect(line).toMatch(LOG_LINE_PATTERN);
                expect(line).toContain(first);
                expect(line).toContain(second);
            }
        });
    });
}
