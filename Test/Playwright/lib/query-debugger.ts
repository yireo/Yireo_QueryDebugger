import {test, expect, Page} from '@playwright/test';
import {spawnSync} from 'child_process';
import {existsSync, mkdirSync, readFileSync, rmSync, statSync} from 'fs';
import {tmpdir} from 'os';
import {join} from 'path';

export const HYVA_THEME = 'Hyva/default-csp';
export const LUMA_THEME = 'Magento/luma';

export const LOG_LINE_PATTERN = /^\[[^\]]+\] queryDebugger\.DEBUG: \(?SELECT /i;

const LOG_FILE = 'var/log/query_debugger.log';
const LOCK_DIR = join(tmpdir(), 'yireo-query-debugger-playwright.lock');
const LOCK_STALE_MS = 120_000;

const env = (name: string): string => (process.env[name] ?? '').trim();

export const adminPath = (): string => env('ADMIN_PATH').replace(/^\/+|\/+$/g, '') || 'admin';

export type QueryDebuggerConfig = {enabled: boolean, maxQueries?: number};

export type AdminUser = {username: string, password: string, email: string, firstname: string, lastname: string};

export const ADMIN_USER: AdminUser = {
    username: 'querydebugger_admin',
    password: env('QUERY_DEBUGGER_ADMIN_PASSWORD') || 'P@ssw0rd1234qd',
    email: 'querydebugger_admin@example.com',
    firstname: 'Query',
    lastname: 'Debugger',
};

/**
 * Run a test body exclusively: The theme, the configuration and the log file are shared by all Playwright workers
 */
export async function withLock<T>(callback: () => Promise<T>): Promise<T> {
    while (true) {
        try {
            mkdirSync(LOCK_DIR);
            break;
        } catch (error) {
            if (existsSync(LOCK_DIR) && Date.now() - statSync(LOCK_DIR).mtimeMs > LOCK_STALE_MS) {
                rmSync(LOCK_DIR, {recursive: true, force: true});
                continue;
            }

            await new Promise(resolve => setTimeout(resolve, 250));
        }
    }

    try {
        return await callback();
    } finally {
        rmSync(LOCK_DIR, {recursive: true, force: true});
    }
}

/**
 * The Loki_FunctionalTests configure endpoint resets the theme to Magento/luma when `theme` is missing,
 * so the theme is passed with every call.
 */
export async function configure(page: Page, theme: string, config: QueryDebuggerConfig, withAdminUser = false) {
    const values: Record<string, number> = {
        'dev/query_debugger/enabled': config.enabled ? 1 : 0,
        'dev/query_debugger/max_queries': config.maxQueries ?? 500,
    };

    const payload: Record<string, unknown> = {theme, config: values};
    if (withAdminUser) {
        values['admin/security/use_form_key'] = 0;
        payload.adminUser = {
            ...ADMIN_USER,
            resources: [
                'Magento_Backend::admin',
                'Magento_Backend::stores',
                'Magento_Backend::stores_settings',
                'Magento_Config::config',
                'Magento_Config::dev',
            ],
        };
    }

    const response = await page.request.post('/loki_functional_tests/index/configure?token=' + env('TEST_TOKEN'), {
        form: {config: JSON.stringify(payload)},
    });

    const body = await response.text();
    let data: any;
    try {
        data = JSON.parse(body);
    } catch (error) {
        throw new Error(`Configure endpoint returned no JSON (status ${response.status()}): ${body.slice(0, 500)}`);
    }

    expect(data.error, 'Configure error').toBeFalsy();

    const themeErrors: string[] = data.result?.theme?.errors ?? [];
    test.skip(themeErrors.some(error => error.includes('not found')), `Theme "${theme}" is not installed`);
    expect(themeErrors, 'Configure theme errors').toEqual([]);

    if (withAdminUser) {
        expect(data.result?.adminUser?.[0]?.errors ?? [], 'Configure admin user errors').toEqual([]);
    }
}

/**
 * Read the log through `docker exec` when PHP lives in another container (PHP_CONTAINER, GitHub Actions),
 * otherwise directly (Hersir, where the Playwright container shares the Magento volume)
 */
function readLogFile(): string {
    const magentoRoot = env('MAGENTO_ROOT') || '/tmp/magento';
    const phpContainer = env('PHP_CONTAINER');

    if (phpContainer) {
        const result = spawnSync('docker', ['exec', '-w', '/tmp/magento', phpContainer, 'sh', '-c', `cat ${LOG_FILE} 2>/dev/null || true`], {
            encoding: 'utf8',
            maxBuffer: 256 * 1024 * 1024,
        });
        if (result.error) {
            throw result.error;
        }

        return result.stdout ?? '';
    }

    const file = join(magentoRoot, LOG_FILE);
    test.skip(!existsSync(join(magentoRoot, 'bin/magento')), `No Magento root found in "${magentoRoot}": set MAGENTO_ROOT or PHP_CONTAINER`);

    return existsSync(file) ? readFileSync(file, 'utf8') : '';
}

/**
 * Return a function that returns all log lines written since this function was called
 */
export function startLogCapture(): () => string[] {
    const offset = readLogFile().length;

    return () => {
        const content = readLogFile();
        const newContent = content.length >= offset ? content.slice(offset) : content;
        return newContent.split('\n').filter(line => line.trim() !== '');
    };
}

/**
 * Relative path with a unique query string, so the full page cache never serves the page
 */
export function uniquePath(path: string): string {
    return path + (path.includes('?') ? '&' : '?') + 'query_debugger=' + Date.now();
}

export function uniqueMarker(): string {
    return 'qd' + Date.now().toString(36) + Math.floor(Math.random() * 1e6).toString(36);
}

export async function openPage(page: Page, path: string) {
    const response = await page.goto('/' + path);
    expect(response, `Response of /${path}`).not.toBeNull();
    expect(response!.status(), `Status of /${path}`).toBeLessThan(400);
}

export async function loginAsAdmin(page: Page) {
    await page.goto('/' + adminPath() + '/');

    const usernameField = page.locator('#username');
    if (await usernameField.count() === 0) {
        return;
    }

    await usernameField.fill(ADMIN_USER.username);
    await page.locator('#login').fill(ADMIN_USER.password);
    await page.locator('.action-login').click();
    await expect(page.locator('#login'), 'Admin login failed').toHaveCount(0);
}

export {test, expect};
