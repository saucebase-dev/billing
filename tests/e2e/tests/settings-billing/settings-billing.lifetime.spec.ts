import { expect, test } from '@e2e/fixtures';
import { SettingsBillingPage } from '../../pages/SettingsBillingPage';

test.describe('Settings Billing Lifetime', () => {
    test('shows a lifetime plan with its purchase and the payments list', async ({
        page,
        laravel,
        loginAs,
        credentials,
    }) => {
        await laravel.callFunction(
            String.raw`Modules\Billing\Tests\Support\BillingTestHelper::ownLifetime`,
            [credentials.user.email],
        );
        await loginAs(credentials.user);

        const billingPage = new SettingsBillingPage(page);
        await billingPage.goto();

        const plan = page.getByTestId('lifetime-plan');
        await expect(plan.getByTestId('lifetime-plan-kind')).toBeVisible();
        await expect(plan.getByTestId('lifetime-plan-name')).toHaveText(
            'Lifetime E2E',
        );
        await expect(plan.getByTestId('lifetime-plan-amount')).toContainText(
            '299.00',
        );
        await expect(plan.getByTestId('lifetime-plan-paid-at')).toBeVisible();
        // Feature names are the fixture's data; the second hides behind the toggle.
        await expect(plan).toContainText('Unlimited projects');
        await expect(plan).not.toContainText('Priority support');

        const featuresToggle = plan.getByTestId('plan-features-toggle');
        await expect(featuresToggle).toHaveAttribute('aria-expanded', 'false');
        await featuresToggle.click();
        await expect(plan).toContainText('Priority support');
        await expect(featuresToggle).toHaveAttribute('aria-expanded', 'true');
        await featuresToggle.press('Enter');
        await expect(plan).not.toContainText('Priority support');
        await expect(featuresToggle).toHaveAttribute('aria-expanded', 'false');

        // One purchase: the card says it all, so no table repeats it.
        await expect(page.getByTestId('payments')).toHaveCount(0);
        await expect(page.getByTestId('settings-billing-panel')).toContainText(
            'Your plan and payments',
        );

        await expect(billingPage.noSubscription).toHaveCount(0);
    });

    test('a discounted lifetime purchase shows its saving and code', async ({
        page,
        laravel,
        loginAs,
        credentials,
    }) => {
        await laravel.callFunction(
            String.raw`Modules\Billing\Tests\Support\BillingTestHelper::ownLifetime`,
            [credentials.user.email, 'lifetime', 10000],
        );
        await loginAs(credentials.user);

        await new SettingsBillingPage(page).goto();

        await expect(page.getByTestId('lifetime-plan')).toHaveCount(1);
        const discount = page
            .getByTestId('payments')
            .getByTestId('payment-discount');
        await expect(discount).toContainText('100.00');
        await expect(discount).toContainText('LAUNCH');
    });

    test('a one-off purchase has no plan card, so the payments list shows it', async ({
        page,
        laravel,
        loginAs,
        credentials,
    }) => {
        await laravel.callFunction(
            String.raw`Modules\Billing\Tests\Support\BillingTestHelper::ownLifetime`,
            [credentials.user.email, 'one_off'],
        );
        await loginAs(credentials.user);

        await new SettingsBillingPage(page).goto();

        await expect(page.getByTestId('lifetime-plan')).toHaveCount(0);
        await expect(page.getByTestId('payments')).toContainText('299.00');
    });
});
