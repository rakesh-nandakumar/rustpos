<?php

namespace App\Services;

use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;

/**
 * Typed read access to the landlord-controlled product-tracking policy
 * (Master Control → Inventory). This is the one place that decides which
 * tracking shapes a tenant's products may have — so a pharmacy-only tenant
 * never has to see (or understand) three technical toggles that would always
 * be set the same way anyway, and a mixed shop is not shown shapes it would
 * never use.
 *
 * A product's tracking is one of five shapes ("profiles"): none, batch,
 * batch + expiry, batch + serial, batch + expiry + serial. Serial and expiry
 * only exist inside a batch, so these are all the combinations there are.
 *
 * The landlord picks one of:
 *  - a locked mode — every product is that one shape and the product form
 *    shows no tracking control at all;
 *  - `flexible` ("custom") — the operator chooses per product, from the
 *    shapes the landlord ticked in `allowed_modes`. Tick all five (the
 *    default, and what every tenant had before this existed) and the product
 *    form keeps its three independent toggles; tick fewer and it shows one
 *    "Tracking" choice offering only those; tick one and it is a locked mode.
 *
 * A locked mode is an OVERLAY, not a rewrite. What a product itself says
 * (its three columns) is stored as saved and never touched by the mode; the
 * mode only decides what the workspace reads *through* it — {@see Product}'s
 * tracking attributes, {@see overlay()} for plain rows and {@see sqlFlag()}
 * for raw SQL all apply {@see forcedFlags()} on the way out. Switch back to
 * `flexible` and every product is tracked as it was set, because nothing was
 * ever overwritten.
 */
class ProductTrackingSettings
{
    public const MODE_NONE = 'none';

    public const MODE_BATCH = 'batch';

    public const MODE_BATCH_EXPIRY = 'batch_expiry';

    public const MODE_BATCH_SERIAL = 'batch_serial';

    public const MODE_BATCH_EXPIRY_SERIAL = 'batch_expiry_serial';

    public const MODE_FLEXIBLE = 'flexible';

    /**
     * Every tracking shape a product can have, in the order they are listed
     * and the order a "nearest allowed shape" tie is broken in.
     *
     * @var list<string>
     */
    public const PROFILES = [
        self::MODE_NONE,
        self::MODE_BATCH,
        self::MODE_BATCH_EXPIRY,
        self::MODE_BATCH_SERIAL,
        self::MODE_BATCH_EXPIRY_SERIAL,
    ];

    /**
     * The tracking flags of every shape. `flexible` is deliberately absent —
     * it means "no single shape, the product decides", which
     * {@see forcedFlags()} represents as null.
     *
     * @var array<string, array{is_batch_tracked: bool, is_serial_tracked: bool, is_expiry_tracked: bool}>
     */
    public const FIXED_FLAGS = [
        self::MODE_NONE => ['is_batch_tracked' => false, 'is_serial_tracked' => false, 'is_expiry_tracked' => false],
        self::MODE_BATCH => ['is_batch_tracked' => true, 'is_serial_tracked' => false, 'is_expiry_tracked' => false],
        self::MODE_BATCH_EXPIRY => ['is_batch_tracked' => true, 'is_serial_tracked' => false, 'is_expiry_tracked' => true],
        self::MODE_BATCH_SERIAL => ['is_batch_tracked' => true, 'is_serial_tracked' => true, 'is_expiry_tracked' => false],
        self::MODE_BATCH_EXPIRY_SERIAL => ['is_batch_tracked' => true, 'is_serial_tracked' => true, 'is_expiry_tracked' => true],
    ];

    /**
     * Human labels + explanations shown in Master Control and, for a locked
     * mode, on the product form in place of the (hidden) toggles.
     *
     * @var array<string, array{label: string, description: string}>
     */
    public const OPTIONS = [
        self::MODE_NONE => [
            'label' => 'No tracking',
            'description' => 'Simple stock only — no batches, no serials, no expiry dates. Good for services or simple retail with no lot or shelf-life concerns.',
        ],
        self::MODE_BATCH => [
            'label' => 'Batch tracking',
            'description' => 'Every product is tracked by batch/lot, with per-consignment cost and price. No serial numbers, no expiry dates.',
        ],
        self::MODE_BATCH_EXPIRY => [
            'label' => 'Batch + Expiry tracking',
            'description' => 'Every product is batch-tracked with an expiry date per batch, sold FEFO (soonest expiry first). Typical of pharmacies, FMCG and groceries.',
        ],
        self::MODE_BATCH_SERIAL => [
            'label' => 'Batch + Serial tracking',
            'description' => 'Every product is batch-tracked and every unit carries its own serial number. No expiry dates. Typical of appliances and electronics.',
        ],
        self::MODE_BATCH_EXPIRY_SERIAL => [
            'label' => 'Full tracking (Batch + Expiry + Serial)',
            'description' => 'Every product is batch-tracked with both an expiry date per batch and a serial number per unit. Typical of high-value pharmaceuticals or medical devices.',
        ],
        self::MODE_FLEXIBLE => [
            'label' => 'Custom — choose per product',
            'description' => 'Each product keeps the tracking it is set to — the person adding a product picks it, from the shapes you tick below. Best for a business whose stock genuinely mixes tracked and untracked goods; untick what the business never uses and it is never offered.',
        ],
    ];

    /**
     * What a shape means when it is one of several on offer — shorter than
     * {@see OPTIONS}, whose wording is written for "every product is …".
     *
     * @var array<string, string>
     */
    public const CHOICE_HINTS = [
        self::MODE_NONE => 'Simple stock, one pool — no batches, serials or expiry dates.',
        self::MODE_BATCH => 'Tracked by batch, each with its own cost and price.',
        self::MODE_BATCH_EXPIRY => 'Batches with an expiry date, sold soonest-expiry first.',
        self::MODE_BATCH_SERIAL => 'Batches where every unit carries its own serial number.',
        self::MODE_BATCH_EXPIRY_SERIAL => 'Batches with an expiry date and a serial number per unit.',
    ];

    /**
     * The label of every shape, keyed by shape in list order — the options of
     * Master Control's "Tracking types to offer" and of the product form's
     * "Tracking" choice.
     *
     * @return array<string, string>
     */
    public static function profileLabels(): array
    {
        $labels = [];

        foreach (self::PROFILES as $profile) {
            $labels[$profile] = self::OPTIONS[$profile]['label'];
        }

        return $labels;
    }

    public function forCurrentTenant(): string
    {
        $tenant = app(CurrentContext::class)->tenant();

        return $tenant ? $this->forTenant($tenant) : self::MODE_FLEXIBLE;
    }

    public function forTenant(Tenant $tenant): string
    {
        // The column, not inventorySection(): every product's tracking
        // attribute asks this, and the rest of that section is not needed.
        return $tenant->settingsRow?->inventory_tracking_mode ?: TenantSetting::INVENTORY_DEFAULTS['tracking_mode'];
    }

    public function mode(): string
    {
        return $this->forCurrentTenant();
    }

    /**
     * The shapes the landlord ticked for `flexible`, in canonical order — all
     * five when nothing was ever chosen. Unknown keys are dropped, and an
     * empty selection reads as "all" rather than as a tenant that can create
     * no product at all.
     *
     * @return list<string>
     */
    public function configuredProfiles(): array
    {
        $tenant = app(CurrentContext::class)->tenant();
        $stored = $tenant?->settingsRow?->inventory_allowed_modes;

        $allowed = array_values(array_intersect(self::PROFILES, is_array($stored) ? $stored : []));

        return $allowed === [] ? self::PROFILES : $allowed;
    }

    /**
     * The one shape every product must have, or null when the operator gets a
     * choice. A locked mode is that mode; `flexible` with a single shape ticked
     * is the same thing by another route.
     */
    public function lockedProfile(): ?string
    {
        $mode = $this->mode();

        if (isset(self::FIXED_FLAGS[$mode])) {
            return $mode;
        }

        $configured = $this->configuredProfiles();

        return count($configured) === 1 ? $configured[0] : null;
    }

    /**
     * Every shape a product in this workspace may have.
     *
     * @return list<string>
     */
    public function allowedProfiles(): array
    {
        $locked = $this->lockedProfile();

        return $locked !== null ? [$locked] : $this->configuredProfiles();
    }

    /**
     * Whether the operator picks the shape per product at all (more than one
     * is on offer). The inverse of "every product is locked to one shape".
     */
    public function isFlexible(): bool
    {
        return count($this->allowedProfiles()) > 1;
    }

    /**
     * Flexible AND every shape on offer — today's behaviour for every tenant
     * that never narrowed it: the product form keeps its three independent
     * toggles. Anything narrower is chosen from a list of what is allowed.
     */
    public function isUnrestricted(): bool
    {
        return count($this->allowedProfiles()) === count(self::PROFILES);
    }

    /**
     * The fixed tracking flags every product is READ with, or null when the
     * operator has a choice (the product's own values stand, subject to
     * {@see allows()} when they are set). Never written onto a product.
     *
     * @return array{is_batch_tracked: bool, is_serial_tracked: bool, is_expiry_tracked: bool}|null
     */
    public function forcedFlags(): ?array
    {
        $locked = $this->lockedProfile();

        return $locked === null ? null : self::FIXED_FLAGS[$locked];
    }

    /**
     * Lays the locked shape over rows read straight off the products table
     * (`toBase()`, `DB::table()`), which skip the model's own overlay. Only the
     * tracking columns a row actually carries are touched; under `flexible`
     * nothing is.
     *
     * @param  iterable<object>  $rows
     */
    public function overlay(iterable $rows): void
    {
        $forced = $this->forcedFlags();

        if ($forced === null) {
            return;
        }

        foreach ($rows as $row) {
            foreach ($forced as $flag => $value) {
                if (property_exists($row, $flag)) {
                    $row->{$flag} = $value;
                }
            }
        }
    }

    /**
     * A tracking column as SQL, with the locked shape laid over it: the column
     * itself under `flexible`, otherwise the constant every product reads as.
     * For raw queries that join `products`.
     *
     * @param  'is_batch_tracked'|'is_serial_tracked'|'is_expiry_tracked'  $flag
     */
    public function sqlFlag(string $column, string $flag): string
    {
        $forced = $this->forcedFlags();

        return $forced === null ? $column : ($forced[$flag] ? '1' : '0');
    }

    /**
     * The shape a set of flags amounts to. Serial and expiry only exist inside
     * a batch, so a product with batch tracking off is "none" whatever else its
     * flags say.
     */
    public static function profileOf(bool $batch, bool $serial, bool $expiry): string
    {
        if (! $batch) {
            return self::MODE_NONE;
        }

        return match (true) {
            $serial && $expiry => self::MODE_BATCH_EXPIRY_SERIAL,
            $serial => self::MODE_BATCH_SERIAL,
            $expiry => self::MODE_BATCH_EXPIRY,
            default => self::MODE_BATCH,
        };
    }

    /** Whether this workspace allows a product tracked with exactly these flags. */
    public function allows(bool $batch, bool $serial, bool $expiry): bool
    {
        return in_array(self::profileOf($batch, $serial, $expiry), $this->allowedProfiles(), true);
    }

    /**
     * The allowed shape closest to the flags asked for — fewest tracking
     * switches different, the earlier shape in {@see PROFILES} on a tie. What a
     * write that bypassed the form (an import, a seeder) is coerced to when it
     * names a shape this workspace does not use.
     */
    public function nearestAllowed(bool $batch, bool $serial, bool $expiry): string
    {
        $wanted = self::FIXED_FLAGS[self::profileOf($batch, $serial, $expiry)];
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($this->allowedProfiles() as $profile) {
            $distance = 0;
            foreach (self::FIXED_FLAGS[$profile] as $flag => $value) {
                $distance += $value === $wanted[$flag] ? 0 : 1;
            }

            if ($distance < $bestDistance) {
                $best = $profile;
                $bestDistance = $distance;
            }
        }

        return $best ?? self::MODE_NONE;
    }

    /**
     * The shape a new product starts as when the operator has a choice: the
     * first one on offer.
     */
    public function defaultProfile(): string
    {
        return $this->allowedProfiles()[0];
    }

    /**
     * The choices for the product form's "Tracking" select, keyed by shape.
     * `$current` is a product's own shape: kept on the list even if it is no
     * longer allowed, so editing such a product does not silently re-shape it.
     *
     * @return array<string, string>
     */
    public function choices(?string $current = null): array
    {
        $options = array_intersect_key(self::profileLabels(), array_flip($this->allowedProfiles()));

        if ($current !== null && ! isset($options[$current]) && isset(self::OPTIONS[$current])) {
            $options[$current] = self::OPTIONS[$current]['label'].' (no longer offered)';
        }

        return $options;
    }

    /**
     * Whether flipping one tracking switch on a product is a change this
     * workspace allows — the product list's quick toggles ask this before
     * offering or accepting a flip. False when the flip would leave the product
     * in a shape that is not on offer, and also when it would change nothing
     * (a serial or expiry switch on a product that is not batch-tracked).
     *
     * @param  'is_batch_tracked'|'is_serial_tracked'|'is_expiry_tracked'  $field
     */
    public function allowsToggling(bool $batch, bool $serial, bool $expiry, string $field): bool
    {
        $before = self::profileOf($batch, $serial, $expiry);
        [$batch, $serial, $expiry] = self::afterToggle($batch, $serial, $expiry, $field);

        return self::profileOf($batch, $serial, $expiry) !== $before
            && $this->allows($batch, $serial, $expiry);
    }

    /**
     * The flags after flipping one switch, with the same knock-on rules the
     * product form follows: serial and expiry cannot outlive batch tracking.
     *
     * @param  'is_batch_tracked'|'is_serial_tracked'|'is_expiry_tracked'  $field
     * @return array{0: bool, 1: bool, 2: bool} batch, serial, expiry
     */
    public static function afterToggle(bool $batch, bool $serial, bool $expiry, string $field): array
    {
        match ($field) {
            'is_batch_tracked' => $batch = ! $batch,
            'is_serial_tracked' => $serial = ! $serial,
            'is_expiry_tracked' => $expiry = ! $expiry,
            default => null,
        };

        if (! $batch) {
            $serial = false;
            $expiry = false;
        }

        return [$batch, $serial, $expiry];
    }

    /**
     * A human sentence describing the current (locked) mode, shown on the
     * product form in place of the tracking toggles. Only meaningful when
     * {@see isFlexible()} is false.
     */
    public function description(): string
    {
        $profile = $this->lockedProfile() ?? self::MODE_FLEXIBLE;
        $label = self::OPTIONS[$profile]['label'] ?? $profile;

        return "Every product in this workspace is tracked as: {$label}.";
    }
}
