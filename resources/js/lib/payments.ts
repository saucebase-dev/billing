import type { LifetimePlan, OneTimePayment } from '../types';

/**
 * Whether the billing panel lists one-time payments. Each lifetime plan card
 * already shows its purchase; the table earns its place with something no card
 * shows: a one-off, a refund, or a discount.
 */
export function showsPayments(
    payments: OneTimePayment[],
    lifetimePlans: LifetimePlan[],
): boolean {
    return (
        payments.length > lifetimePlans.length ||
        payments.some(
            (payment) =>
                payment.status === 'refunded' || payment.discount_amount > 0,
        )
    );
}
