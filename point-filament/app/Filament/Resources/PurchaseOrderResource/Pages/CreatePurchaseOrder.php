<?php

namespace App\Filament\Resources\PurchaseOrderResource\Pages;

use App\Filament\Resources\PurchaseOrderResource;
use App\Filament\Support\Perm;
use App\Models\Purchasing\PurchaseOrder;
use App\Services\Ai\AiRecommendationSettings;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\Ai\RecommendationExplainer;
use App\Services\CurrentContext;
use App\Services\PurchaseOrderService;
use App\Support\Ai\AiBrand;
use App\Support\DraftKey;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

class CreatePurchaseOrder extends CreateRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * A deep link from the AI Recommendations hub
     * (?branch=&supplier=&ai=1&mode=) pre-fills the form exactly as if the
     * buyer had picked that supplier/branch themselves and clicked "AI
     * Recommendations" — built from the exact same
     * PurchaseOrderResource::aiRecommendationRows() the action below uses, so
     * the two paths can never disagree. Silently skipped (never throws, never
     * blocks the page loading) when the query isn't a valid, accessible
     * AI handoff — the buyer just lands on a blank form instead.
     */
    public function mount(): void
    {
        parent::mount();

        if (request()->query('ai') !== '1') {
            return;
        }

        $branchId = (int) request()->query('branch', 0);
        $supplierId = (int) request()->query('supplier', 0);

        if (! $branchId || ! $supplierId || ! app(CurrentContext::class)->canAccessBranch($branchId)) {
            return;
        }

        $mode = request()->query('mode') === OrderRecommendationEngine::MODE_REORDER_LEVEL
            ? OrderRecommendationEngine::MODE_REORDER_LEVEL
            : OrderRecommendationEngine::MODE_AI;

        $included = collect(PurchaseOrderResource::aiRecommendationRows($supplierId, $branchId, $mode))
            ->filter(fn (array $r): bool => $r['include'])
            ->values();

        if ($included->isEmpty()) {
            return;
        }

        $this->form->fill([
            ...$this->form->getRawState(),
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'ai_generated' => true,
            'ai_summary' => ['mode' => $mode, 'generated_at' => now()->toIso8601String()],
            'items' => $included->map(fn (array $r): array => [
                'product_id' => $r['ai_row']['product_id'],
                'unit_id' => $r['ai_row']['unit_id'] ?? null,
                'quantity' => $r['quantity'],
                'unit_cost' => $r['unit_cost'],
                'ai_recommended_quantity' => $r['ai_row']['recommended_quantity'],
                'ai_reason' => RecommendationExplainer::toStoredReason($r['ai_row']),
            ])->all(),
        ]);

        Notification::make()
            ->title(AiBrand::NAME.' pre-filled '.$included->count().' item(s) — review and save.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [$this->aiRecommendAction()];
    }

    /**
     * "✨ AI Recommendations" — opens a modal pre-filled with Vellix AI's
     * order recommendations for the chosen supplier/branch (see
     * OrderRecommendationEngine), lets the buyer review/edit/deselect rows,
     * then merges the accepted ones into the `items` repeater below.
     *
     * A PAGE header action, not a form-schema one: Get/Set only resolve
     * against the schema component an action is actually attached to
     * (Filament\Actions\Action::resolveDefaultClosureDependencyForEvaluationByName()),
     * and a Section's own headerActions() are not part of that lookup at
     * all — so reading/writing the surrounding form's state here goes
     * through $this->form->getRawState() / ->fill() instead, the same
     * mechanism CreateRecord itself uses internally (see its
     * "create another" flow) and EditTenant.php's section-save actions use
     * throughout. The action's OWN modal schema below (mode, recommendations)
     * is a normal mounted-action schema and uses Get/Set as usual.
     */
    protected function aiRecommendAction(): Action
    {
        return Action::make('aiRecommend')
            ->label(AiBrand::BUTTON_LABEL)
            ->icon(Heroicon::OutlinedSparkles)
            ->color('primary')
            ->visible(fn (): bool => Perm::can('isms_purchase_orders', 'ai_recommend') && app(AiRecommendationSettings::class)->enabled())
            ->disabled(fn (): bool => blank($this->form->getRawState()['supplier_id'] ?? null) || blank($this->form->getRawState()['branch_id'] ?? null))
            ->tooltip(function (): ?string {
                $state = $this->form->getRawState();

                return (blank($state['supplier_id'] ?? null) || blank($state['branch_id'] ?? null))
                    ? 'Pick a supplier and branch first'
                    : null;
            })
            ->modalWidth('7xl')
            ->modalHeading(AiBrand::MODAL_HEADING)
            ->modalDescription(AiBrand::TAGLINE)
            ->modalSubmitActionLabel(AiBrand::SUBMIT_LABEL)
            ->fillForm(function (): array {
                $state = $this->form->getRawState();
                $supplierId = $state['supplier_id'] ?? null;
                $branchId = $state['branch_id'] ?? null;

                return [
                    'supplier_id' => $supplierId,
                    'branch_id' => $branchId,
                    'mode' => OrderRecommendationEngine::MODE_AI,
                    'recommendations' => PurchaseOrderResource::aiRecommendationRows(
                        $supplierId ? (int) $supplierId : null,
                        $branchId ? (int) $branchId : null,
                        OrderRecommendationEngine::MODE_AI,
                    ),
                ];
            })
            ->schema([
                Hidden::make('supplier_id'),
                Hidden::make('branch_id'),
                Radio::make('mode')
                    ->hiddenLabel()
                    ->inline()
                    ->options([
                        OrderRecommendationEngine::MODE_AI => 'AI recommendations',
                        OrderRecommendationEngine::MODE_REORDER_LEVEL => 'Below reorder level only',
                    ])
                    ->descriptions([
                        OrderRecommendationEngine::MODE_AI => AiBrand::NAME.' weighs sales velocity, trends, stock cover, supplier lead time and open orders. Always includes every product below its reorder level, plus everything it predicts you will run short of.',
                        OrderRecommendationEngine::MODE_REORDER_LEVEL => 'Strictly the products whose stock has hit their reorder level. Quantities are still calculated by '.AiBrand::NAME.'.',
                    ])
                    ->live()
                    ->afterStateUpdated(fn (Set $set, Get $get, $state) => $set(
                        'recommendations',
                        PurchaseOrderResource::aiRecommendationRows(
                            $get('supplier_id') ? (int) $get('supplier_id') : null,
                            $get('branch_id') ? (int) $get('branch_id') : null,
                            (string) $state,
                        ),
                    )),
                Placeholder::make('summary')
                    ->hiddenLabel()
                    ->content(fn (Get $get): string => PurchaseOrderResource::aiRecommendationSummary(
                        $get('branch_id') ? (int) $get('branch_id') : null,
                        $get('recommendations') ?? [],
                    ))
                    ->columnSpanFull(),
                Repeater::make('recommendations')
                    ->hiddenLabel()
                    ->schema([
                        Hidden::make('ai_row'),
                        Checkbox::make('include')->label('Include'),
                        Placeholder::make('product_display')
                            ->label('Product')
                            ->content(fn (Get $get): string => trim(($get('ai_row')['product_name'] ?? '').(filled($get('ai_row')['sku'] ?? null) ? ' ('.$get('ai_row')['sku'].')' : ''))),
                        Placeholder::make('signal_display')
                            ->label('Signal')
                            ->content(fn (Get $get): string => RecommendationExplainer::SIGNAL_LABELS[$get('ai_row')['signal'] ?? ''] ?? '—'),
                        Placeholder::make('on_hand_display')
                            ->label('On hand')
                            ->content(fn (Get $get): string => PurchaseOrderResource::trimNumber((float) ($get('ai_row')['on_hand'] ?? 0))),
                        Placeholder::make('velocity_display')
                            ->label('Avg/day')
                            ->content(fn (Get $get): string => PurchaseOrderResource::trimNumber((float) ($get('ai_row')['velocity_per_day'] ?? 0))),
                        Placeholder::make('cover_display')
                            ->label('Cover (days)')
                            ->content(fn (Get $get): string => ($get('ai_row')['days_of_cover'] ?? null) === null ? '—' : PurchaseOrderResource::trimNumber((float) $get('ai_row')['days_of_cover'])),
                        Placeholder::make('incoming_display')
                            ->label('Incoming')
                            ->content(fn (Get $get): string => PurchaseOrderResource::trimNumber((float) ($get('ai_row')['incoming'] ?? 0))),
                        TextInput::make('quantity')
                            ->label('Order qty')
                            ->numeric()->minValue(0)->required(),
                        TextInput::make('unit_cost')
                            ->label('Unit cost')
                            ->numeric()->minValue(0)->prefix('Rs.'),
                        Placeholder::make('reasoning_display')
                            ->label('AI reasoning')
                            ->content(fn (Get $get): string => implode(' ', $get('ai_row')['reasons'] ?? []))
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->columnSpanFull(),
            ])
            ->action(function (array $data): void {
                $included = collect($data['recommendations'] ?? [])->filter(fn (array $r): bool => (bool) ($r['include'] ?? false));

                if ($included->isEmpty()) {
                    Notification::make()->title('No rows were selected — nothing added.')->warning()->send();

                    return;
                }

                $current = $this->form->getRawState();
                $existing = collect($current['items'] ?? [])
                    ->reject(fn (?array $item): bool => blank($item['product_id'] ?? null))
                    ->values();
                $existingProductIds = $existing->pluck('product_id')->map(fn ($id) => (int) $id)->all();

                $newLines = $included
                    ->reject(fn (array $r): bool => in_array((int) ($r['ai_row']['product_id'] ?? 0), $existingProductIds, true))
                    ->map(function (array $r): array {
                        $row = $r['ai_row'];

                        return [
                            'product_id' => $row['product_id'],
                            'unit_id' => $row['unit_id'] ?? null,
                            'quantity' => $r['quantity'],
                            'unit_cost' => $r['unit_cost'],
                            'ai_recommended_quantity' => $row['recommended_quantity'],
                            'ai_reason' => RecommendationExplainer::toStoredReason($row),
                        ];
                    })
                    ->values();

                $this->form->fill([
                    ...$current,
                    'items' => $existing->concat($newLines)->values()->all(),
                    'ai_generated' => true,
                    'ai_summary' => [
                        'mode' => $data['mode'],
                        'generated_at' => now()->toIso8601String(),
                    ],
                ]);

                Notification::make()->title(AiBrand::NAME.' added '.$newLines->count().' item(s) to this order.')->success()->send();
            });
    }

    /**
     * Routed entirely through PurchaseOrderService::create() (po_number
     * generation, item creation, audit log) rather than a plain
     * Eloquent create — matches the source controller's store() exactly,
     * which never calls PurchaseOrder::create() directly itself.
     */
    /**
     * The form keeps a draft in the browser while it is being filled (see
     * purchase-order-draft.blade.php); it has served its purpose once the
     * order is saved. Only the next page can delete it — this one is about to
     * be redirected away from.
     */
    protected function afterCreate(): void
    {
        DraftKey::clearOnNextPage(DraftKey::for('purchase-order.create'));
    }

    protected function handleRecordCreation(array $data): PurchaseOrder
    {
        PurchaseOrderResource::assertBranchAccessible((int) $data['branch_id']);

        return app(PurchaseOrderService::class)->create(
            header: [
                'supplier_id' => (int) $data['supplier_id'],
                'branch_id' => (int) $data['branch_id'],
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'ai_generated' => (bool) ($data['ai_generated'] ?? false),
                'ai_summary' => $data['ai_summary'] ?? null,
            ],
            lines: array_map(fn (array $item): array => [
                'product_id' => (int) $item['product_id'],
                'unit_id' => isset($item['unit_id']) ? (int) $item['unit_id'] : null,
                'quantity' => (float) $item['quantity'],
                'unit_cost' => isset($item['unit_cost']) ? (float) $item['unit_cost'] : null,
                'ai_recommended_quantity' => isset($item['ai_recommended_quantity']) ? (float) $item['ai_recommended_quantity'] : null,
                'ai_reason' => $item['ai_reason'] ?? null,
            ], $data['items']),
        );
    }
}
