<x-filament-panels::page>
    <x-slot name="heading">
        Invoice Template
    </x-slot>

    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
        <div class="mb-4">
            <h3 class="text-lg font-semibold">Default Invoice Templates</h3>
            <p class="text-sm text-gray-500 dark:text-gray-400">These are the default invoice templates used across all tenants. Below are previews with sample data.</p>
        </div>

        @php
            $dummyData = $this->getDummyInvoiceData();
            $business = new \App\Support\Invoice\InvoiceBusiness(
                name: $dummyData['business']['name'],
                address: $dummyData['business']['address'],
                phone: $dummyData['business']['phone'],
                email: $dummyData['business']['email'],
                logo: null,
                description: null,
                website: null,
                registrationNo: '123456789',
                tin: '987654321',
                taxRegistrationNo: 'VAT123456',
                vatEnabled: false,
                footerNote: null,
                branches: [['label' => 'Main Branch', 'address' => '123 Business Street', 'phone' => null]],
            );
        @endphp

        <!-- Templates Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <!-- Template 1 -->
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
                <h4 class="text-md font-semibold mb-3">Default</h4>

                <!-- Template 1 Tabs -->
                <div class="mb-3">
                    <div class="inline-flex rounded-lg bg-gray-100 dark:bg-gray-700 p-1">
                        <button type="button" wire:click="setDefaultTab('a4')" class="{{ $defaultTab === 'a4' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">A4</button>
                        <button type="button" wire:click="setDefaultTab('80mm')" class="{{ $defaultTab === '80mm' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">80mm</button>
                    </div>
                </div>

                <!-- Template 1 A4 -->
                @if($defaultTab === 'a4')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.a4', [
                        'doc' => new \App\Support\Invoice\InvoiceDocument(
                            business: $business,
                            number: $dummyData['invoice']['number'],
                            physicalReference: null,
                            issuedAt: $dummyData['invoice']['date'],
                            customer: [
                                'name' => $dummyData['customer']['name'],
                                'address' => $dummyData['customer']['address'],
                                'phone' => $dummyData['customer']['phone'],
                                'email' => $dummyData['customer']['email'],
                                'nic' => null,
                                'isRegistered' => true,
                                'deliveryAddress' => null,
                            ],
                            meta: [
                                'branch' => 'Main Branch',
                                'rep' => 'John Smith',
                                'offlineReference' => null,
                                'offlineSoldAt' => null,
                            ],
                            lines: collect($dummyData['items'])->map(fn($item) => new \App\Support\Invoice\InvoiceDocumentLine(
                                name: $item['name'],
                                sku: $item['sku'],
                                quantity: $item['quantity'],
                                unit: null,
                                unitPrice: $item['unit_price'],
                                grossTotal: $item['total'],
                                discountType: null,
                                discountValue: 0,
                                discountAmount: $item['discount'],
                                lineTotal: $item['total'],
                                vatRate: 0,
                                vatAmount: 0,
                            ))->toArray(),
                            vatBreakdown: [],
                            discountBreakdown: [],
                            payments: $dummyData['payments'],
                            grossSubtotal: $dummyData['invoice']['subtotal'],
                            lineDiscountTotal: 0,
                            invoiceDiscountTotal: 0,
                            vatTotal: $dummyData['invoice']['vat'],
                            netTotal: $dummyData['invoice']['total'],
                            paidAmount: $dummyData['invoice']['paid'],
                            balance: $dummyData['invoice']['balance'],
                            tenderedAmount: $dummyData['invoice']['paid'],
                            changeAmount: 0,
                            currencySymbol: 'Rs.',
                            note: null,
                            isSample: true,
                            paymentStatus: 'Paid',
                            orderStatus: null,
                            amendedFrom: null,
                            loyalty: null,
                        ),
                        'preview' => true,
                    ])
                </div>
                @endif

                <!-- Template 1 80mm -->
                @if($defaultTab === '80mm')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden bg-gray-50 dark:bg-gray-900 p-4 transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.thermal80', [
                        'doc' => new \App\Support\Invoice\InvoiceDocument(
                            business: $business,
                            number: $dummyData['invoice']['number'],
                            physicalReference: null,
                            issuedAt: $dummyData['invoice']['date'],
                            customer: [
                                'name' => $dummyData['customer']['name'],
                                'address' => $dummyData['customer']['address'],
                                'phone' => $dummyData['customer']['phone'],
                                'email' => $dummyData['customer']['email'],
                                'nic' => null,
                                'isRegistered' => true,
                                'deliveryAddress' => null,
                            ],
                            meta: [
                                'branch' => 'Main Branch',
                                'rep' => 'John Smith',
                                'offlineReference' => null,
                                'offlineSoldAt' => null,
                            ],
                            lines: collect($dummyData['items'])->map(fn($item) => new \App\Support\Invoice\InvoiceDocumentLine(
                                name: $item['name'],
                                sku: $item['sku'],
                                quantity: $item['quantity'],
                                unit: null,
                                unitPrice: $item['unit_price'],
                                grossTotal: $item['total'],
                                discountType: null,
                                discountValue: 0,
                                discountAmount: $item['discount'],
                                lineTotal: $item['total'],
                                vatRate: 0,
                                vatAmount: 0,
                            ))->toArray(),
                            vatBreakdown: [],
                            discountBreakdown: [],
                            payments: $dummyData['payments'],
                            grossSubtotal: $dummyData['invoice']['subtotal'],
                            lineDiscountTotal: 0,
                            invoiceDiscountTotal: 0,
                            vatTotal: $dummyData['invoice']['vat'],
                            netTotal: $dummyData['invoice']['total'],
                            paidAmount: $dummyData['invoice']['paid'],
                            balance: $dummyData['invoice']['balance'],
                            tenderedAmount: $dummyData['invoice']['paid'],
                            changeAmount: 0,
                            currencySymbol: 'Rs.',
                            note: null,
                            isSample: true,
                            paymentStatus: 'Paid',
                            orderStatus: null,
                            amendedFrom: null,
                            loyalty: null,
                        ),
                        'preview' => true,
                    ])
                </div>
                @endif

                <!-- Template 1 Details -->
                <div class="mt-4 p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg border border-blue-200 dark:border-blue-800">
                    <h5 class="font-semibold text-blue-900 dark:text-blue-100 mb-1 text-sm">Template Details</h5>
                    <div class="text-xs text-blue-800 dark:text-blue-200 space-y-0.5">
                        <p><strong>Name:</strong> Default</p>
                        <p><strong>Description:</strong> Classic invoice layout</p>
                        <p><strong>Status:</strong> Active</p>
                    </div>
                </div>
            </div>

            <!-- Template 2 -->
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
                <h4 class="text-md font-semibold mb-3">Template 2</h4>

                <!-- Template 2 Tabs -->
                <div class="mb-3">
                    <div class="inline-flex rounded-lg bg-gray-100 dark:bg-gray-700 p-1">
                        <button type="button" wire:click="setTemplate2Tab('a4')" class="{{ $template2Tab === 'a4' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">A4</button>
                        <button type="button" wire:click="setTemplate2Tab('80mm')" class="{{ $template2Tab === '80mm' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">80mm</button>
                    </div>
                </div>

                @php
                    $doc2 = new \App\Support\Invoice\InvoiceDocument(
                        business: $business,
                        number: $dummyData['invoice']['number'],
                        physicalReference: null,
                        issuedAt: $dummyData['invoice']['date'],
                        customer: [
                            'name' => $dummyData['customer']['name'],
                            'address' => $dummyData['customer']['address'],
                            'phone' => $dummyData['customer']['phone'],
                            'email' => $dummyData['customer']['email'],
                            'nic' => null,
                            'isRegistered' => true,
                            'deliveryAddress' => null,
                        ],
                        meta: [
                            'branch' => 'Main Branch',
                            'rep' => 'John Smith',
                            'offlineReference' => null,
                            'offlineSoldAt' => null,
                        ],
                        lines: collect($dummyData['items'])->map(fn($item) => new \App\Support\Invoice\InvoiceDocumentLine(
                            name: $item['name'],
                            sku: $item['sku'],
                            quantity: $item['quantity'],
                            unit: null,
                            unitPrice: $item['unit_price'],
                            grossTotal: $item['total'],
                            discountType: null,
                            discountValue: 0,
                            discountAmount: $item['discount'],
                            lineTotal: $item['total'],
                            vatRate: 0,
                            vatAmount: 0,
                        ))->toArray(),
                        vatBreakdown: [],
                        discountBreakdown: [],
                        payments: $dummyData['payments'],
                        grossSubtotal: $dummyData['invoice']['subtotal'],
                        lineDiscountTotal: 0,
                        invoiceDiscountTotal: 0,
                        vatTotal: $dummyData['invoice']['vat'],
                        netTotal: $dummyData['invoice']['total'],
                        paidAmount: $dummyData['invoice']['paid'],
                        balance: $dummyData['invoice']['balance'],
                        tenderedAmount: $dummyData['invoice']['paid'],
                        changeAmount: 0,
                        currencySymbol: 'Rs.',
                        note: null,
                        isSample: true,
                        paymentStatus: 'Paid',
                        orderStatus: null,
                        amendedFrom: null,
                        loyalty: null,
                    );
                @endphp

                <!-- Template 2 A4 -->
                @if($template2Tab === 'a4')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.template2.a4', ['doc' => $doc2, 'preview' => true])
                </div>
                @endif

                <!-- Template 2 80mm -->
                @if($template2Tab === '80mm')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden bg-gray-50 dark:bg-gray-900 p-4 transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.template2.thermal80', ['doc' => $doc2, 'preview' => true])
                </div>
                @endif

                <!-- Template 2 Details -->
                <div class="mt-4 p-3 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg border border-emerald-200 dark:border-emerald-800">
                    <h5 class="font-semibold text-emerald-900 dark:text-emerald-100 mb-1 text-sm">Template Details</h5>
                    <div class="text-xs text-emerald-800 dark:text-emerald-200 space-y-0.5">
                        <p><strong>Name:</strong> Template 2 (Modern)</p>
                        <p><strong>Description:</strong> Dark sidebar design with emerald accents</p>
                        <p><strong>Status:</strong> Active</p>
                    </div>
                </div>
            </div>

            <!-- Template 3 -->
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
                <h4 class="text-md font-semibold mb-3">Template 3</h4>

                <!-- Template 3 Tabs -->
                <div class="mb-3">
                    <div class="inline-flex rounded-lg bg-gray-100 dark:bg-gray-700 p-1">
                        <button type="button" wire:click="setTemplate3Tab('a4')" class="{{ $template3Tab === 'a4' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">A4</button>
                        <button type="button" wire:click="setTemplate3Tab('80mm')" class="{{ $template3Tab === '80mm' ? 'bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow' : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white' }} px-3 py-1.5 rounded-md text-xs font-medium transition-colors">80mm</button>
                    </div>
                </div>

                <!-- Template 3 A4 -->
                @if($template3Tab === 'a4')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.template3.a4', ['doc' => $doc2, 'preview' => true])
                </div>
                @endif

                <!-- Template 3 80mm -->
                @if($template3Tab === '80mm')
                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden bg-gray-50 dark:bg-gray-900 p-4 transform scale-50 origin-top-left w-[210%]">
                    @include('invoices.print.template3.thermal80', ['doc' => $doc2, 'preview' => true])
                </div>
                @endif

                <!-- Template 3 Details -->
                <div class="mt-4 p-3 bg-indigo-50 dark:bg-indigo-900/20 rounded-lg border border-indigo-200 dark:border-indigo-800">
                    <h5 class="font-semibold text-indigo-900 dark:text-indigo-100 mb-1 text-sm">Template Details</h5>
                    <div class="text-xs text-indigo-800 dark:text-indigo-200 space-y-0.5">
                        <p><strong>Name:</strong> Template 3 (Card Style)</p>
                        <p><strong>Description:</strong> Modern card design with indigo band</p>
                        <p><strong>Status:</strong> Active</p>
                    </div>
                </div>
            </div>

            <!-- Custom Template -->
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
                <h4 class="text-md font-semibold mb-3">Custom Template</h4>

                <div class="mb-3">
                    <div class="inline-flex rounded-lg bg-gray-100 dark:bg-gray-700 p-1">
                        <button type="button" class="bg-white dark:bg-gray-600 text-gray-900 dark:text-white shadow px-3 py-1.5 rounded-md text-xs font-medium transition-colors">80mm Only</button>
                    </div>
                </div>

                <div class="border border-gray-200 dark:border-gray-700 rounded-lg overflow-hidden bg-gray-50 dark:bg-gray-900 p-8 flex items-center justify-center h-64">
                    <div class="text-center">
                        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">Create your own custom 80mm thermal template</p>
                        <a href="{{ route('filament.central.resources.custom-invoice-templates.create') }}" class="inline-flex items-center px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-md text-sm font-medium transition-colors">
                            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                            </svg>
                            Create Custom Template
                        </a>
                    </div>
                </div>

                <!-- Custom Template Details -->
                <div class="mt-4 p-3 bg-purple-50 dark:bg-purple-900/20 rounded-lg border border-purple-200 dark:border-purple-800">
                    <h5 class="font-semibold text-purple-900 dark:text-purple-100 mb-1 text-sm">Template Details</h5>
                    <div class="text-xs text-purple-800 dark:text-purple-200 space-y-0.5">
                        <p><strong>Name:</strong> Custom Builder</p>
                        <p><strong>Description:</strong> Build your own 80mm template</p>
                        <p><strong>Status:</strong> 80mm thermal only</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
