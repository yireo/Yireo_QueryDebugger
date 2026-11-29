import {test, LUMA_THEME} from '@yireo-query-debugger/query-debugger';
import {defineQueryDebuggerTests} from '@yireo-query-debugger/query-debugger-tests';

/**
 * See query-debugger-hyva-test.spec.ts for Hyva
 */
test.describe('Query Debugger (Luma)', function () {
    defineQueryDebuggerTests(LUMA_THEME);
});
