<?php

declare(strict_types=1);

namespace Versus\Service;

defined('ABSPATH') || exit;

use Versus\Contract\HasHooks;
use Versus\Repository\CompareRepository;
use Versus\Vendor\StorefrontKit\Compare\CompareEngine;

/**
 * Thin adapter over the storefront-kit {@see CompareEngine}.
 *
 * Injects this plugin's text-domain ('versus'), option prefix ('versus_'),
 * asset URLs and labels into the namespace-neutral engine, and supplies the
 * closures the engine needs: one to render the packaged loop/single buttons,
 * one to render the comparison table, and a field resolver for any non-standard
 * column. All compare orchestration (endpoint, nonce, enqueue, AJAX, guest
 * cookie, difference highlighting) lives in the kit; this class only supplies
 * localisation, option storage, asset paths and the table/button markup.
 */
final class VersusService implements HasHooks
{
    private const OPTION = 'versus_settings';

    private const SHORTCODE = 'versus';

    public const PRUNE_HOOK = 'versus_prune_guests';

    private const WISHLIST_ACTION = 'versus_compare_wishlist';

    private ?CompareEngine $engine = null;

    public function __construct(
        private readonly CompareRepository $repository,
    ) {
        // The engine ships with storefront-kit >= 1.4.0. When present, wire it
        // with this plugin's text-domain / option prefix / asset URLs. Otherwise
        // leave the service inert (see registerHooks()).
        if (! class_exists(CompareEngine::class)) {
            return;
        }

        $this->engine = new CompareEngine(
            repository: $this->repository,
            ajaxAction: 'versus_compare_toggle',
            clearAjaxAction: 'versus_compare_clear',
            nonceAction: 'versus_compare',
            scriptObjectName: 'versusCompare',
            assetHandle: 'versus',
            styleUrl: \Versus\Plugin::instance()->url('assets/css/compare.css'),
            scriptUrl: \Versus\Plugin::instance()->url('assets/js/compare.js'),
            version: \Versus\VERSION,
            endpoint: 'versus-compare',
            guestCookie: 'versus_compare_session',
            loopButtonTemplate: 'compare-button',
            singleButtonTemplate: 'compare-button',
            tableTemplate: 'compare-table',
            comparisonFields: $this->comparisonFields(),
            labels: [
                'add'            => __('Compare', 'plogins-versus'),
                'remove'         => __('Remove', 'plogins-versus'),
                'account'        => __('Compare', 'plogins-versus'),
                'feature'        => __('Feature', 'plogins-versus'),
                'login_required' => __('Please log in to compare products.', 'plogins-versus'),
                'not_found'      => __('Product not found.', 'plogins-versus'),
                'clear_error'    => __('Could not clear the comparison.', 'plogins-versus'),
                'error'          => __('Something went wrong. Please try again.', 'plogins-versus'),
                'limit_notice'   => __('You can compare up to {limit} products. The oldest item was removed.', 'plogins-versus'),
            ],
            isEnabled: fn (): bool => $this->isEnabled(),
            settings: fn (): array => $this->settings(),
            renderTemplate: function (string $template, array $context): void {
                $this->renderTemplate($template, $context);
            },
            renderTable: function (string $template, array $context): string {
                ob_start();
                $this->renderTemplate($template, $context);

                return (string) ob_get_clean();
            },
            fieldResolver: fn (\WC_Product $product, string $key): array => ['-', '-'],
        );
    }

    public function registerHooks(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'registerExporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'registerEraser']);
        add_action('delete_user', [$this->repository, 'clearForUser']);
        add_action(self::PRUNE_HOOK, [$this, 'pruneGuests']);
        add_action('init', [$this, 'schedulePrune']);

        if ($this->engine instanceof CompareEngine) {
            $this->engine->registerHooks();

            // After the engine registers its endpoint on init:10.
            add_action('init', [$this, 'maybeFlushRewriteRules'], 20);

            add_shortcode(self::SHORTCODE, [$this, 'renderShortcode']);
            add_action('template_redirect', [$this, 'preventCaching']);

            // Shortlist fires this under the wishlist; without Shortlist it never runs.
            add_action('shortlist_after_wishlist_items', [$this, 'renderWishlistCompare'], 20);
            add_action('admin_post_' . self::WISHLIST_ACTION, [$this, 'handleWishlistCompare']);
            add_action('admin_post_nopriv_' . self::WISHLIST_ACTION, [$this, 'handleWishlistCompare']);

            return;
        }

        // TODO: storefront-kit < 1.4.0 has no CompareEngine. Bump the
        // `wppoland/storefront-kit` constraint (composer update) to enable the
        // comparison. No hooks are registered until the engine is present.
    }

    /**
     * Guest rows are keyed by the cookie only, which lives six months.
     */
    public function schedulePrune(): void
    {
        if (! wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK);
        }
    }

    public function pruneGuests(): void
    {
        $this->repository->pruneGuestsOlderThan(gmdate('Y-m-d H:i:s', time() - MONTH_IN_SECONDS * 6));
    }

    /**
     * @param array<string, array<string, mixed>> $exporters
     * @return array<string, array<string, mixed>>
     */
    public function registerExporter(array $exporters): array
    {
        $exporters['versus'] = [
            'exporter_friendly_name' => __('Compare list', 'plogins-versus'),
            'callback'               => [$this, 'export'],
        ];

        return $exporters;
    }

    /**
     * @param array<string, array<string, mixed>> $erasers
     * @return array<string, array<string, mixed>>
     */
    public function registerEraser(array $erasers): array
    {
        $erasers['versus'] = [
            'eraser_friendly_name' => __('Compare list', 'plogins-versus'),
            'callback'             => [$this, 'erase'],
        ];

        return $erasers;
    }

    /**
     * The compare list is capped to a few items, so one page holds it all.
     *
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        $ids  = $user instanceof \WP_User ? $this->repository->findProductIds($user->ID, null) : [];

        if ($ids === []) {
            return ['data' => [], 'done' => true];
        }

        return [
            'data' => [[
                'group_id'    => 'versus-compare',
                'group_label' => __('Compare list', 'plogins-versus'),
                'item_id'     => 'versus-compare-' . $user->ID,
                'data'        => array_map(
                    static fn (int $id): array => ['name' => __('Product ID', 'plogins-versus'), 'value' => (string) $id],
                    $ids,
                ),
            ]],
            'done' => true,
        ];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $user    = get_user_by('email', $email);
        $removed = $user instanceof \WP_User && $this->repository->findProductIds($user->ID, null) !== [];

        if ($removed) {
            $this->repository->clear($user->ID, null);
        }

        return ['items_removed' => $removed, 'items_retained' => false, 'messages' => [], 'done' => true];
    }

    /**
     * Flush once after an install, update or activation, so the compare
     * endpoint resolves without a manual Permalinks re-save.
     */
    public function maybeFlushRewriteRules(): void
    {
        if (! get_option(\Versus\Migrator::FLUSH_FLAG)) {
            return;
        }

        delete_option(\Versus\Migrator::FLUSH_FLAG);
        flush_rewrite_rules(false);
    }

    /**
     * `[versus]`: the visitor's own comparison table, the same one My Account
     * shows, on any page (guests included when guests are allowed).
     */
    public function renderShortcode(): string
    {
        if (! $this->engine instanceof CompareEngine || ! $this->engine->canUse()) {
            return '';
        }

        $this->engine->enqueueOnDemand();

        return $this->engine->renderCompareTable();
    }

    /**
     * "Compare these" under a Shortlist wishlist with two or more products.
     *
     * do_action() hands a one-item array of objects over as the bare object,
     * so a one-product wishlist arrives as a WC_Product, not an array.
     *
     * @param mixed $products The wishlist products Shortlist passes.
     */
    public function renderWishlistCompare(mixed $products): void
    {
        if (! is_array($products) || ! $this->engine instanceof CompareEngine || ! $this->engine->canUse()) {
            return;
        }

        $ids = [];

        foreach ($products as $product) {
            if ($product instanceof \WC_Product) {
                $ids[] = $product->get_id();
            }
        }

        if (count($ids) < 2) {
            return;
        }

        $this->engine->enqueueOnDemand();

        $this->renderTemplate('wishlist-compare', [
            'product_ids' => $ids,
            'max_items'   => $this->engine->getMaxItems(),
            'action'      => self::WISHLIST_ACTION,
        ]);
    }

    /**
     * Form target of "Compare these": the comparison becomes the wishlist
     * products, then the shopper lands on the comparison table.
     */
    public function handleWishlistCompare(): void
    {
        check_admin_referer(self::WISHLIST_ACTION);

        if (! $this->engine instanceof CompareEngine || ! $this->engine->canUse()) {
            wp_safe_redirect(wc_get_page_permalink('myaccount'));
            exit;
        }

        $raw = isset($_POST['product_ids']) ? (array) wp_unslash($_POST['product_ids']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to int on the next line.
        $ids = array_values(array_filter(array_map('absint', $raw)));

        $this->engine->compareOnly($ids);

        wp_safe_redirect($this->engine->getCompareUrl());
        exit;
    }

    /**
     * The table is read from a per-visitor cookie, so the comparison page
     * must never come out of a page cache.
     */
    public function preventCaching(): void
    {
        if (! $this->engine instanceof CompareEngine || ! is_page()) {
            return;
        }

        $pageId = (int) get_queried_object_id();
        $post = get_post($pageId);

        if ($pageId !== $this->engine->comparePageId()
            && ! ($post instanceof \WP_Post && has_shortcode($post->post_content, self::SHORTCODE))
        ) {
            return;
        }

        nocache_headers();

        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    private function isEnabled(): bool
    {
        return (bool) ($this->settings()['enabled'] ?? false);
    }

    /**
     * Ordered map of field key => row label for the standard fields the merchant
     * has enabled. Resolved by the engine itself (price/sku/availability/
     * description).
     *
     * @return array<string, string>
     */
    private function comparisonFields(): array
    {
        $labels = [
            'price'        => __('Price', 'plogins-versus'),
            'sku'          => __('SKU', 'plogins-versus'),
            'availability' => __('Availability', 'plogins-versus'),
            'description'  => __('Description', 'plogins-versus'),
        ];

        $enabled = $this->settings()['fields'] ?? [];
        $enabled = is_array($enabled) ? $enabled : [];

        $fields = [];

        foreach ($labels as $key => $label) {
            if (! empty($enabled[$key])) {
                $fields[$key] = $label;
            }
        }

        return $fields;
    }

    /**
     * Stored settings merged over packaged defaults.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $stored = get_option(self::OPTION, []);

        if (! is_array($stored)) {
            $stored = [];
        }

        /** @var array<string, mixed> $defaults */
        $defaults = require VERSUS_DIR . 'config/defaults.php';

        return array_merge($defaults, $stored);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderTemplate(string $template, array $context): void
    {
        $file = VERSUS_DIR . 'templates/' . $template . '.php';

        if (! is_readable($file)) {
            return;
        }

        extract($context, EXTR_SKIP);
        require $file;
    }
}
