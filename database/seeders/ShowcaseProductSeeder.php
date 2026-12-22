<?php

namespace Modules\Billing\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Billing\Enums\BillingScheme;
use Modules\Billing\Enums\Currency;
use Modules\Billing\Enums\PlanKind;
use Modules\Billing\Models\Product;
use Modules\Billing\Models\Promotion;
use Modules\Billing\Settings\BillingSettings;

/**
 * The demo site's plans, for a made-up developer tool. Between them they use
 * every option the pricing page reads: a free plan, monthly and yearly prices
 * with a discount, a highlighted plan, a one-time price, a plan with no price
 * that links to sales, and per-plan button labels and small print.
 *
 * They carry no provider IDs: claiming an ID we do not own would make the push
 * skip them and checkout fail against a price Stripe has never heard of.
 * `ShowcaseBillingDatabaseSeeder` pushes them once every seeder has run.
 *
 * A real app defines its own products, which is why these are demo content
 * rather than install data.
 */
class ShowcaseProductSeeder extends Seeder
{
    /** The plans this seeder owns, and the only ones the demo may push. */
    public const SLUGS = ['free', 'pro', 'team', 'lifetime', 'enterprise'];

    /** Pro's entitlements, which Team builds on and Lifetime grants for good. */
    private const PRO_ENTITLEMENTS = [
        'features' => ['custom_domains' => true, 'webhooks' => true],
        'limits' => ['projects' => null, 'api_requests' => 1000000],
    ];

    public function run(): void
    {
        foreach ($this->plans() as $order => $plan) {
            // An app has one free plan. One it already has (a template's own) stays.
            if ($plan['kind'] === PlanKind::Free && Product::where('kind', PlanKind::Free)->where('slug', '!=', $plan['slug'])->exists()) {
                continue;
            }

            $product = Product::updateOrCreate(
                ['slug' => $plan['slug']],
                [
                    'sku' => $plan['slug'],
                    'name' => $plan['name'],
                    'description' => $plan['description'],
                    'display_order' => $order + 1,
                    'is_visible' => true,
                    'is_highlighted' => $plan['slug'] === 'pro',
                    'is_active' => true,
                    'trial_days' => $plan['trial_days'] ?? null,
                    'features' => $plan['features'],
                    'metadata' => $plan['metadata'],
                    'kind' => $plan['kind'],
                    'entitlements' => $plan['entitlements'],
                    'trial_entitlements' => $plan['trial_entitlements'] ?? null,
                    'replaces_product_id' => isset($plan['replaces'])
                        ? Product::where('slug', $plan['replaces'])->value('id')
                        : null,
                ],
            );

            foreach ($plan['prices'] as $price) {
                $product->prices()->updateOrCreate(
                    ['interval' => $price['interval'], 'amount' => $price['amount']],
                    [
                        'currency' => Currency::default(),
                        'billing_scheme' => BillingScheme::FlatRate,
                        'interval_count' => $price['interval'] === null ? null : 1,
                        'is_active' => true,
                        'metadata' => $price['metadata'] ?? null,
                    ] + $price,
                );
            }
        }

        $this->launchPromotion();
    }

    /**
     * Lifetime at a launch price for the first 50 buyers, so the pricing page
     * shows a promotion. Local until `CatalogPush` creates it at the provider;
     * keyed on its code, and its terms set only once, so reseeding keeps the
     * provider's ID and count. A LAUNCH with other terms is the app's own
     * offer: it is neither changed nor put on Lifetime.
     */
    private function launchPromotion(): void
    {
        $lifetime = Product::where('slug', 'lifetime')->first()?->prices()->first();

        if (! $lifetime) {
            return;
        }

        $terms = [
            'percent_off' => null,
            'amount_off' => 10000,
            'currency' => Currency::default()->value,
            'duration' => 'once',
            'duration_in_months' => null,
            'max_redemptions' => 50,
        ];

        $promotion = Promotion::firstOrCreate(['code' => 'LAUNCH'], [
            'provider' => app(BillingSettings::class)->gateway,
            'expires_at' => now()->addDays(60),
        ] + $terms);

        if ($promotion->fill($terms)->isDirty()) {
            $this->command?->outputComponents()->warn('Billing: a LAUNCH promotion with other terms exists and was left as it is, so the demo\'s launch price was skipped.');

            return;
        }

        $lifetime->update(['promotion_id' => $promotion->id]);
    }

    /**
     * @return list<array{slug: string, name: string, kind: PlanKind, trial_days?: int, entitlements: array<string, mixed>, trial_entitlements?: array<string, mixed>, replaces?: string, description: string, features: list<string>, metadata: array<string, string>, prices: list<array{interval: ?string, amount: int, metadata?: array<string, string>}>}>
     */
    private function plans(): array
    {
        return [
            [
                'slug' => 'free',
                'name' => 'Free',
                'kind' => PlanKind::Free,
                'entitlements' => ['limits' => ['projects' => 3, 'api_requests' => 10000]],
                'description' => 'Everything you need to ship a side project.',
                'features' => ['3 projects', '10k API requests / month', 'Community support'],
                'metadata' => [
                    'tagline' => 'For side projects',
                    'cta_label' => 'Start for free',
                    'after_cta' => 'No card required',
                ],
                'prices' => [
                    ['interval' => 'month', 'amount' => 0],
                    ['interval' => 'year', 'amount' => 0],
                ],
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'kind' => PlanKind::Subscription,
                'trial_days' => 14,
                'entitlements' => self::PRO_ENTITLEMENTS,
                'trial_entitlements' => ['features' => ['custom_domains' => false], 'limits' => ['api_requests' => 10000]],
                'description' => 'No limits on projects, and the tools to run them in production.',
                'features' => ['Unlimited projects', '1M API requests / month', 'Custom domains', 'Webhooks', 'Priority email support'],
                'metadata' => [
                    'tagline' => 'For solo developers',
                    'after_cta' => 'Cancel anytime',
                ],
                'prices' => [
                    ['interval' => 'month', 'amount' => 2900],
                    ['interval' => 'year', 'amount' => 29000, 'metadata' => ['badge' => 'Save 17%', 'original_price' => '34800']],
                ],
            ],
            [
                'slug' => 'team',
                'name' => 'Team',
                'kind' => PlanKind::Subscription,
                'entitlements' => [
                    'features' => [...self::PRO_ENTITLEMENTS['features'], 'roles' => true, 'audit_logs' => true, 'sso' => true],
                    'limits' => [...self::PRO_ENTITLEMENTS['limits'], 'members' => 25],
                ],
                'description' => 'Work together on every project, up to 25 members.',
                'features' => ['Everything in Pro', 'Up to 25 members', 'Roles & permissions', 'Audit logs', 'SSO (SAML)'],
                'metadata' => [
                    'tagline' => 'For growing teams',
                    'after_cta' => 'Cancel anytime',
                ],
                'prices' => [
                    ['interval' => 'month', 'amount' => 7900],
                    ['interval' => 'year', 'amount' => 79000, 'metadata' => ['badge' => 'Save 17%', 'original_price' => '94800']],
                ],
            ],
            [
                'slug' => 'lifetime',
                'name' => 'Lifetime',
                'kind' => PlanKind::Lifetime,
                'replaces' => 'pro',
                'entitlements' => self::PRO_ENTITLEMENTS,
                'description' => 'Pro, paid once and never again.',
                'features' => ['Everything in Pro, forever', 'All future updates'],
                'metadata' => [
                    'tagline' => 'Pay once, own it',
                    'cta_label' => 'Buy lifetime',
                    'after_cta' => 'One payment, yours forever',
                ],
                'prices' => [
                    ['interval' => null, 'amount' => 29900],
                ],
            ],
            [
                'slug' => 'enterprise',
                'name' => 'Enterprise',
                'kind' => PlanKind::Subscription,
                'entitlements' => [
                    'features' => ['custom_domains' => true, 'webhooks' => true, 'roles' => true, 'audit_logs' => true, 'sso' => true],
                    'limits' => ['projects' => null, 'api_requests' => null, 'members' => null],
                ],
                'description' => 'Custom limits, contracts and support for large organisations.',
                'features' => ['Unlimited members', 'Uptime SLA', 'Dedicated support engineer', 'Self-hosted option'],
                'metadata' => [
                    'tagline' => 'For large organisations',
                    'cta_label' => 'Contact sales',
                    'cta_url' => 'mailto:sales@example.com',
                ],
                'prices' => [],
            ],
        ];
    }
}
