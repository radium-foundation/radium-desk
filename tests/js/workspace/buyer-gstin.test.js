import { describe, expect, it } from 'vitest';
import { validateGstinStrict } from '../../../resources/js/workspace/correct-customer-details-dialog';

describe('validateGstinStrict', () => {
    it('accepts the official sample 06ABZPS3297F2ZU', () => {
        const result = validateGstinStrict('06ABZPS3297F2ZU');

        expect(result.valid).toBe(true);
        expect(result.message).toBe('Valid 15-char GSTIN (State 06)');
    });

    it('rejects a bad check digit', () => {
        const result = validateGstinStrict('06ABZPS3297F2Z9');

        expect(result.valid).toBe(false);
        expect(result.message).toBe('Invalid GSTIN check digit');
    });

    it('rejects the wrong length', () => {
        const result = validateGstinStrict('06ABZ');

        expect(result.valid).toBe(false);
        expect(result.message).toBe('Enter 15 characters (5/15)');
    });

    it('normalizes lowercase letters and spaces before checking', () => {
        expect(validateGstinStrict('06abzps3297f2zu').valid).toBe(true);
        expect(validateGstinStrict('06 ABZPS 3297F2ZU').valid).toBe(true);
        expect(validateGstinStrict('  06abzps3297f2z9  ').message).toBe('Invalid GSTIN check digit');
    });
});
