import {test, expect, configure, withLock, loginAsAdmin, adminPath, getMode, LUMA_THEME} from '@yireo-query-debugger/query-debugger';

const SECTION_PATH = 'admin/system_config/edit/section/dev/';

test.describe('Query Debugger (Admin Panel)', function () {
    test('shows the settings in the Developer section', async function ({page}) {
        test.skip(getMode() !== 'developer', 'The Developer section is only available in developer mode');
        await withLock(async () => {
            await configure(page, LUMA_THEME, {enabled: false}, true);
            await loginAsAdmin(page);
            await page.goto('/' + adminPath() + '/' + SECTION_PATH);

            const groupHeader = page.locator('#dev_query_debugger-head');
            await expect(groupHeader, 'Query Debugger group').toBeVisible();
            await expect(groupHeader).toContainText('Query Debugger');
            if (!(await page.locator('#dev_query_debugger_enabled').isVisible())) {
                await groupHeader.click();
            }

            const enabled = page.locator('#dev_query_debugger_enabled');
            const maxQueriesRow = page.locator('#row_dev_query_debugger_max_queries');
            await expect(enabled).toBeVisible();

            const inherit = page.locator('#dev_query_debugger_enabled_inherit');
            if (await inherit.count() > 0 && await inherit.isChecked()) {
                await inherit.uncheck();
            }

            await enabled.selectOption('0');
            await expect(maxQueriesRow).toBeHidden();

            await enabled.selectOption('1');
            await expect(maxQueriesRow).toBeVisible();
            await expect(maxQueriesRow).toContainText('Maximum queries per request or process');
        });
    });

    test('rejects a negative maximum number of queries', async function ({page}) {
        test.skip(getMode() !== 'developer', 'The Developer section is only available in developer mode');
        await withLock(async () => {
            await configure(page, LUMA_THEME, {enabled: false}, true);
            await loginAsAdmin(page);
            await page.goto('/' + adminPath() + '/' + SECTION_PATH);

            const groupHeader = page.locator('#dev_query_debugger-head');
            await expect(groupHeader, 'Query Debugger group').toBeVisible();
            if (!(await page.locator('#dev_query_debugger_enabled').isVisible())) {
                await groupHeader.click();
            }

            const inherit = page.locator('#dev_query_debugger_enabled_inherit');
            if (await inherit.count() > 0 && await inherit.isChecked()) {
                await inherit.uncheck();
            }
            await page.locator('#dev_query_debugger_enabled').selectOption('1');

            const maxQueriesInherit = page.locator('#dev_query_debugger_max_queries_inherit');
            if (await maxQueriesInherit.count() > 0 && await maxQueriesInherit.isChecked()) {
                await maxQueriesInherit.uncheck();
            }

            await page.locator('#dev_query_debugger_max_queries').fill('-1');
            await page.locator('#save').click();

            await expect(page.locator('#dev_query_debugger_max_queries-error')).toBeVisible();
            await expect(page).toHaveURL(new RegExp(SECTION_PATH));
        });
    });
});
