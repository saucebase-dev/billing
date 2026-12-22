import { describe, expect, it } from 'vitest';
import type { LifetimePlan, OneTimePayment } from '../types';
import { showsPayments } from './payments';

const plan: LifetimePlan = {
    name: 'Lifetime',
    amount: 29900,
    currency: 'USD',
    paid_at: null,
    features: [],
};

const payment = (overrides: Partial<OneTimePayment> = {}): OneTimePayment => ({
    id: 1,
    name: 'Lifetime',
    amount: 29900,
    currency: 'USD',
    status: 'succeeded',
    paid_at: null,
    discount_amount: 0,
    promotion_code: null,
    ...overrides,
});

describe('showsPayments', () => {
    it('hides payments the lifetime cards already show', () => {
        expect(showsPayments([], [])).toBe(false);
        expect(showsPayments([payment()], [plan])).toBe(false);
    });

    it('shows a payment no card shows, and a refund', () => {
        expect(showsPayments([payment()], [])).toBe(true);
        expect(showsPayments([payment({ status: 'refunded' })], [plan])).toBe(
            true,
        );
    });

    it('shows a discounted lifetime purchase, whose card leaves the saving out', () => {
        expect(
            showsPayments(
                [payment({ amount: 19900, discount_amount: 10000 })],
                [plan],
            ),
        ).toBe(true);
    });
});
