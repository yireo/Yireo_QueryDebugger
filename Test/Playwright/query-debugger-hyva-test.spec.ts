import {test, HYVA_THEME} from '@yireo-query-debugger/query-debugger';
import {defineQueryDebuggerTests} from '@yireo-query-debugger/query-debugger-tests';

/**
 * See query-debugger-test.spec.ts for Luma
 */
test.describe('Query Debugger (Hyva)', function () {
    defineQueryDebuggerTests(HYVA_THEME);
});
