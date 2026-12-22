@php
    use App\Models\Central\CustomInvoiceTemplate;
    /** @var CustomInvoiceTemplate $record */
    /** @var array $variables */
    /** @var array $paperSizes */
    /** @var string $layoutJson */
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $record->name }} — Invoice Designer</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Courier+New&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        @import url('https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css');

        .canvas-grid {
            background-image:
                linear-gradient(to right, #e5e7eb 1px, transparent 1px),
                linear-gradient(to bottom, #e5e7eb 1px, transparent 1px);
            background-size: 10mm 10mm;
            background-position: 0 0, 0 0;
        }

        .canvas-sheet {
            background: #ffffff;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18);
            position: relative;
            overflow: hidden;
        }

        .design-element {
            position: absolute;
            border: 1px dashed transparent;
            border-radius: 2px;
            cursor: move;
            box-sizing: border-box;
            overflow: hidden;
            white-space: pre-wrap;
            word-wrap: break-word;
            transition: border-color 0.15s, box-shadow 0.15s, background-color 0.15s;
            z-index: 1;
        }

        .design-element.selected {
            border-color: #2563eb;
            background-color: rgba(37, 99, 235, 0.08);
            box-shadow: 0 0 0 1px #2563eb, 0 0 4px rgba(37, 99, 235, 0.3);
            z-index: 10;
        }

        .design-element .handle {
            position: absolute;
            width: 6px;
            height: 6px;
            background: #2563eb;
            border: 1.5px solid #ffffff;
            border-radius: 50%;
            display: none;
        }

        .design-element.selected .handle {
            display: block;
        }

        .handle-nw { top: -4px; left: -4px; cursor: nw-resize; }
        .handle-ne { top: -4px; right: -4px; cursor: ne-resize; }
        .handle-sw { bottom: -4px; left: -4px; cursor: ne-resize; }
        .handle-se { bottom: -4px; right: -4px; cursor: nw-resize; }

        .design-element .element-content {
            display: flex;
            align-items: center;
            justify-content: center;
            height: 100%;
            padding: 1px 2px;
            pointer-events: none;
            font-family: 'Courier New', monospace;
        }

        .element-ghost {
            opacity: 0.5;
            border-style: dotted !important;
            pointer-events: none;
        }

        .variable-item {
            cursor: grab;
            user-select: none;
        }

        .variable-item:active {
            cursor: grabbing;
        }

        .variable-item.dragging {
            opacity: 0.4;
        }

        .scrollbar-hide::-webkit-scrollbar {
            display: none;
        }
        .scrollbar-hide {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }

        @media print {
            .no-print { display: none !important; }
        }
    </style>
</head>
<body class="bg-gray-50 h-screen overflow-hidden text-gray-900 font-sans">

    <!-- Top Bar -->
    <header class="no-print bg-white border-b border-gray-200 px-6 py-3 flex items-center justify-between shadow-sm z-20">
        <div class="flex items-center gap-4">
            <h1 class="text-lg font-bold text-gray-900">Invoice Template Designer</h1>
            <span class="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 text-xs font-medium border border-blue-100">
                {{ $record->name }}
            </span>
        </div>

        <div class="flex items-center gap-2">
            <div class="flex items-center gap-2 bg-white p-1 rounded-lg border border-gray-200 shadow-sm">
                <label class="text-xs font-medium text-gray-500">Paper:</label>
                <select
                    x-model="paperSize"
                    x-on:change="changePaperSize"
                    class="bg-transparent border-none text-sm rounded px-2 py-1 focus:ring-0 cursor-pointer"
                >
                    <option x-for="size in paperSizes" :key="size[0]" :value="size[0]" x-text="size[1]"></option>
                </select>
            </div>

            <button
                @click="saveLayout"
                x-ref="saveBtn"
                class="flex items-center gap-2 px-5 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-medium shadow-sm transition"
            >
                <i class="fas fa-save"></i> Save Design
            </button>

            <button
                @click="previewInvoice"
                class="flex items-center gap-2 px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium shadow-sm transition"
            >
                <i class="fas fa-eye"></i> Preview
            </button>

            <button
                wire:navigate href="{{ route('filament.resources.custom-invoice-templates.index') }}"
                class="flex items-center gap-2 px-5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-medium transition"
            >
                <i class="fas fa-arrow-left"></i> Back to Templates
            </button>
        </div>
    </header>

    <!-- Main Layout -->
    <div class="flex flex-1 overflow-hidden no-print">
        <!-- Left Sidebar: Variables Palette -->
        <aside class="w-80 bg-gray-50 border-r border-gray-200 flex flex-col z-10">
            <div class="p-4 border-b border-gray-200 flex-shrink-0">
                <h2 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-3">Drag &amp; Drop</h2>
                <p class="text-xs text-gray-500 mb-2">Drag variables onto the canvas to place them anywhere on your invoice design.</p>
                
                <div class="relative">
                    <i class="fas fa-search absolute left-2.5 top-2.5 text-gray-400 text-xs"></i>
                    <input
                        type="text"
                        x-model="search"
                        placeholder="Search variables..."
                        class="w-full pl-9 pr-3 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                    >
                </div>
            </div>

            <div class="flex-1 overflow-y-auto p-2 space-y-3 scrollbar-hide">
                <template x-for="category in filteredCategories" :key="category.id">
                    <div class="mb-1">
                        <h3 class="text-xs font-bold text-gray-400 uppercase mb-1 px-1">{{ category.label }}</h3>
                        <div class="space-y-0.5">
                            <template x-for="variable in category.variables" :key="variable.id">
                                <div
                                    x-data="{ isDragging: false }"
                                    draggable="true"
                                    @dragstart="paletteDragStart($event, variable)"
                                    @dragend="paletteDragEnd"
                                    @mousedown="paletteMouseDown(variable)"
                                    @mouseup="paletteMouseUp"
                                    @mousemove="paletteMouseMove($event)"
                                    :class="[
                                        'variable-item flex items-center justify-between px-3 py-2 bg-white border border-gray-200 rounded cursor-grab hover:bg-gray-50 text-sm',
                                        isDragging ? 'opacity-40' : ''
                                    ]"
                                >
                                    <div class="flex items-center gap-2 flex-1 min-w-0">
                                        <span
                                            :class="variable.type === 'image' ? 'text-blue-500' : 'text-gray-700'"
                                            class="text-truncate"
                                            x-text="variable.label"
                                        ></span>
                                        <code class="text-[10px] text-gray-400 font-mono">{{ variable.id }}</code>
                                    </div>
                                    <span
                                        x-show="variable.type === 'image'"
                                        class="bg-blue-50 text-blue-600 text-[10px] px-1.5 py-0.5 rounded"
                                        x-text="variable.type"
                                    ></span>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <div class="mt-4 pt-3 border-t border-gray-200">
                    <h3 class="text-xs font-bold text-gray-400 uppercase mb-1 px-1">Layout Elements</h3>
                    <div class="space-y-0.5">
                        <template x-for="el in layoutElements" :key="el.id">
                            <div
                                x-data="{ isDragging: false }"
                                draggable="true"
                                @dragstart="layoutElementDragStart($event, el)"
                                @dragend="paletteDragEnd"
                                @mousedown="paletteMouseDown(el)"
                                @mouseup="paletteMouseUp"
                                @mousemove="paletteMouseMove($event)"
                                :class="[
                                    'variable-item flex items-center justify-between px-3 py-2 bg-white border border-gray-200 rounded cursor-grab hover:bg-gray-50 text-sm',
                                    isDragging ? 'opacity-40' : ''
                                ]"
                            >
                                <div class="flex items-center gap-2 flex-1 min-w-0">
                                    <span class="text-gray-700 text-truncate" x-text="el.label"></span>
                                    <code class="text-[10px] text-gray-400 font-mono">{{ el.type }}</code>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Center: Canvas -->
        <main class="flex-1 relative bg-gray-100 overflow-auto flex items-center justify-center">
            <div
                x-ref="canvasWrapper"
                class="relative"
                @dragover.prevent="canvasDragOver"
                @drop="canvasDrop"
                @mousedown="clearSelection"
            >
                <!-- Paper size indicator -->
                <div class="absolute top-2 left-2 z-10 bg-white/90 backdrop-blur px-3 py-1 rounded text-xs font-medium text-gray-600 border border-gray-200 shadow-sm"
                     x-text="paperSizeLabel"></div>

                <div
                    class="canvas-sheet"
                    :style="sheetStyle"
                >
                    <div class="canvas-grid absolute inset-0"></div>

                    <!-- Design Elements -->
                    <template x-for="el in elements" :key="el.id">
                        <div
                            x-data="{ isDragging: false, dragStartX: 0, dragStartY: 0, elX: el.x, elY: el.y, resizing: false, resizeHandle: null, resizeStartX: 0, resizeStartY: 0, resizeStartW: 0, resizeStartH: 0 }"
                            :class="['design-element', { selected: selectedId === el.id }]"
                            :style="elementStyle(el)"
                            @mousedown.self="selectElement(el.id, $event)"
                            @mousedown.right.prevent.self="selectElement(el.id, $event)"
                            @mousedown.nw.handle.self="startResize($event, el, 'nw', $event.target)"
                            @mousedown.ne.handle.self="startResize($event, el, 'ne', $event.target)"
                            @mousedown.sw.handle.self="startResize($event, el, 'sw', $event.target)"
                            @mousedown.se.handle.self="startResize($event, el, 'se', $event.target)"
                            @mouseup.self="stopDrag"
                            @mouseleave.self="if (isDragging) stopDrag"
                            @mousemove.self="handleElementDrag($event)"
                        >
                            <div class="element-content" x-text="resolveElementContent(el)"></div>

                            <!-- Selection handles -->
                            <template x-if="selectedId === el.id">
                                <div class="handle handle-nw"></div>
                                <div class="handle handle-ne"></div>
                                <div class="handle handle-sw"></div>
                                <div class="handle handle-se"></div>
                                <!-- Delete button -->
                                <button
                                    @click.stop="deleteElement(el.id)"
                                    class="absolute top-0 right-0 -mt-2 -mr-2 bg-red-500 hover:bg-red-600 text-white p-1 rounded-full shadow-sm transition"
                                    title="Delete"
                                >
                                    <i class="fas fa-trash text-[10px]"></i>
                                </button>
                                <!-- Duplicate button -->
                                <button
                                    @click.stop="duplicateElement(el.id)"
                                    class="absolute top-0 left-0 -mt-2 -ml-2 bg-blue-500 hover:bg-blue-600 text-white p-1 rounded-full shadow-sm transition"
                                    title="Duplicate"
                                >
                                    <i class="fas fa-copy text-[10px]"></i>
                                </button>
                            </template>
                        </div>
                    </template>

                    <!-- Drop zone indicator -->
                    <div
                        x-show="dropTarget"
                        class="absolute border-2 border-dashed border-blue-500 bg-blue-50"
                        :style="`left: ${dropTarget.x}mm; top: ${dropTarget.y}mm; width: ${dropTarget.w}mm; height: ${dropTarget.h}mm; z-index: 50;`"
                    ></div>
                </div>
            </div>

            <!-- Canvas controls -->
            <div class="absolute bottom-4 right-4 z-30 flex gap-1 bg-white rounded-lg shadow-lg p-1 border border-gray-200">
                <button
                    @click="zoomOut"
                    class="w-8 h-8 flex items-center justify-center text-gray-600 hover:bg-gray-100 rounded text-xs"
                    title="Zoom Out"
                >
                    <i class="fas fa-minus"></i>
                </button>
                <span class="px-2 py-1 text-xs font-medium text-gray-600 bg-gray-50 rounded" x-text="zoomPercent + '%'"></span>
                <button
                    @click="zoomIn"
                    class="w-8 h-8 flex items-center justify-center text-gray-600 hover:bg-gray-100 rounded text-xs"
                    title="Zoom In"
                >
                    <i class="fas fa-plus"></i>
                </button>
            </div>
        </main>

        <!-- Right Sidebar: Properties -->
        <aside class="w-80 bg-white border-l border-gray-200 flex flex-col z-10">
            <div class="flex-1 overflow-y-auto p-4 scrollbar-hide">
                <template x-if="selectedElement">
                    <div class="space-y-5">
                        <div>
                            <h2 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-3">Element Properties</h2>
                            <div class="flex items-center gap-2 mb-3">
                                <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs font-medium"
                                      :class="selectedElement.type === 'variable' ? 'bg-blue-50 text-blue-700 border border-blue-100' : 'bg-gray-100 text-gray-600 border border-gray-200'"
                                      x-text="selectedElement.type"></span>
                                <span class="text-xs text-gray-500 font-mono" x-text="selectedElement.id"></span>
                            </div>
                        </div>

                        <!-- Content / Variable -->
                        <template x-if="selectedElement.type === 'variable' || selectedElement.type === 'text' || selectedElement.type === 'image'">
                            <div>
                                <label class="text-xs font-medium text-gray-500 block mb-1.5">
                                    <span x-text="selectedElement.type === 'variable' ? 'Variable' : selectedElement.type === 'image' ? 'Image' : 'Content'"></span>
                                </label>
                                <select
                                    x-model="selectedElement.variable"
                                    x-on:change="updateElement"
                                    class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                >
                                    <option value="">-- Static content --</option>
                                    <template x-for="category in filteredCategories" :key="category.id">
                                        <optgroup :label="category.label" class="text-xs">
                                            <template x-for="variable in category.variables" :key="variable.id">
                                                <option :value="variable.id" x-text="variable.label"></option>
                                            </template>
                                        </optgroup>
                                    </template>
                                </select>
                                <template x-if="selectedElement.type === 'text' && (!selectedElement.variable || selectedElement.variable === '')">
                                    <div class="mt-2">
                                        <label class="text-xs font-medium text-gray-500 block mb-1">Static Text</label>
                                        <input
                                            type="text"
                                            x-model="selectedElement.content"
                                            x-on:change="updateElement"
                                            class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                        >
                                    </div>
                                </template>
                            </div>
                        </template>

                        <!-- Position -->
                        <div>
                            <label class="text-xs font-medium text-gray-500 block mb-1.5">Position (mm)</label>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">X</label>
                                    <input
                                        type="number"
                                        x-model="selectedElement.x"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                </div>
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Y</label>
                                    <input
                                        type="number"
                                        x-model="selectedElement.y"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                </div>
                            </div>
                        </div>

                        <!-- Size -->
                        <div>
                            <label class="text-xs font-medium text-gray-500 block mb-1.5">Size (mm)</label>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Width</label>
                                    <input
                                        type="number"
                                        x-model="selectedElement.width"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                </div>
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Height</label>
                                    <input
                                        type="number"
                                        x-model="selectedElement.height"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                </div>
                            </div>
                        </div>

                        <!-- Typography -->
                        <div>
                            <label class="text-xs font-medium text-gray-500 block mb-1.5">Typography</label>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Font Family</label>
                                    <select
                                        x-model="selectedElement.style.fontFamily"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                        <option value="Courier New">Courier New</option>
                                        <option value="Arial">Arial</option>
                                        <option value="Helvetica">Helvetica</option>
                                        <option value="Times New Roman">Times New Roman</option>
                                        <option value="Verdana">Verdana</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Size (px)</label>
                                    <input
                                        type="number"
                                        x-model="selectedElement.style.fontSize"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-2 mt-2">
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Color</label>
                                    <div class="flex items-center gap-2">
                                        <input
                                            type="color"
                                            x-model="selectedElement.style.color"
                                            x-on:change="updateElement"
                                            class="w-8 h-8 border-0 p-0 rounded cursor-pointer"
                                        >
                                        <span class="text-[10px] text-gray-400 font-mono" x-text="selectedElement.style.color"></span>
                                    </div>
                                </div>
                                <div>
                                    <label class="text-[10px] font-medium text-gray-400 block mb-1">Align</label>
                                    <select
                                        x-model="selectedElement.style.textAlign"
                                        x-on:change="updateElement"
                                        class="w-full px-2.5 py-2 text-sm border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none"
                                    >
                                        <option value="left">Left</option>
                                        <option value="center">Center</option>
                                        <option value="right">Right</option>
                                    </select>
                                </div>
                            </div>
                            <div class="flex items-center gap-2 mt-2">
                                <label class="text-xs font-medium text-gray-500">Bold</label>
                                <input
                                    type="checkbox"
                                    x-model="selectedElement.style.fontWeight"
                                    x-on:change="updateElement"
                                    true-value="bold"
                                    false-value="normal"
                                    class="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                                >
                            </div>
                        </div>

                        <!-- Actions -->
                        <div class="pt-4 border-t border-gray-100">
                            <button
                                @click="deleteElement(selectedElement.id)"
                                class="w-full py-2.5 bg-red-50 hover:bg-red-100 text-red-600 rounded text-sm font-medium border border-red-100 transition"
                            >
                                <i class="fas fa-trash mr-2"></i> Delete Element
                            </button>
                        </div>
                    </div>
                </template>

                <template x-if="!selectedElement">
                    <div class="flex flex-col items-center justify-center h-full text-gray-400">
                        <div class="bg-gray-100 rounded-full p-4 mb-3">
                            <i class="fas fa-arrows-alt text-2xl"></i>
                        </div>
                        <p class="text-xs font-medium text-gray-600 mb-1">No element selected</p>
                        <p class="text-[10px] text-gray-400 max-w-xs text-center">
                            Drag a variable from the left onto the canvas,<br>
                            or click an element to edit it.
                        </p>
                    </div>
                </template>
            </div>

            <div class="border-t border-gray-200 p-4 bg-gray-50">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">Elements:</span>
                    <span class="text-xs font-medium text-gray-900" x-text="elements.length"></span>
                </div>
                <div class="mt-1 flex items-center justify-between">
                    <span class="text-xs text-gray-500">Paper:</span>
                    <span class="text-xs font-medium text-gray-900" x-text="paperSizeLabel"></span>
                </div>
            </div>
        </aside>
    </div>

    <!-- Save Status Toast -->
    <div x-data="{ showing: false }"
         x-show="showing"
         x-transition
         class="no-print fixed bottom-6 right-6 z-50 bg-green-900 text-white px-4 py-3 rounded-lg shadow-lg flex items-center gap-2"
    >
        <i class="fas fa-check-circle text-green-400"></i>
        <span class="text-sm font-medium">Design saved successfully</span>
    </div>

    <!-- Preview Modal -->
    <div x-data="{ previewOpen: false }"
         x-show="previewOpen"
         x-transition
         class="no-print fixed inset-0 z-50 bg-black/60 backdrop-blur-sm flex items-center justify-center"
    >
        <div class="bg-white rounded-lg shadow-2xl w-full max-w-4xl h-full flex flex-col max-h-[90vh]">
            <div class="p-4 border-b border-gray-200 flex items-center justify-between">
                <h3 class="text-lg font-bold text-gray-900">Invoice Preview</h3>
                <button @click="previewOpen = false" class="text-gray-500 hover:text-gray-700">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            <div class="flex-1 overflow-auto p-4">
                <div class="flex justify-center">
                    <iframe
                        ref="previewFrame"
                        class="w-full max-w-[210mm] h-full"
                        :src="previewUrl"
                        frameborder="0"
                    ></iframe>
                </div>
            </div>
            <div class="p-3 border-t border-gray-200 flex justify-end gap-2">
                <button @click="previewOpen = false" class="px-4 py-2 text-gray-600 hover:bg-gray-100 rounded text-sm">Close</button>
                <button
                    @click="window.print()"
                    class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded text-sm"
                >
                    <i class="fas fa-print mr-2"></i> Print
                </button>
            </div>
        </div>
    </div>

    <script>
        // Alpine.js is globally available via Filament
        function invoiceDesigner() {
            return {
                record: @js($record),
                variables: @js($variables),
                paperSizes: @js($paperSizes),
                paperSize: '{{ $record->paper_size ?? 'thermal80' }}',
                layoutJson: @js($layoutJson),
                elements: [],
                selectedId: null,
                search: '',
                zoom: 1,
                dropTarget: null,

                // Dragged item from palette
                draggedItem: null,
                draggedType: null, // 'variable' | 'element'
                dragOffsetX: 0,
                dragOffsetY: 0,

                // Canvas drag state
                canvasDragStart: null,
                canvasDragOrigin: null,

                init() {
                    this.elements = JSON.parse(JSON.stringify(this.layoutJson || []));
                    if (this.elements.length === 0) {
                        this.elements = this.defaultLayoutFor(this.paperSize);
                    }
                    // Assign IDs to any elements missing them
                    this.elements = this.elements.map((el, i) => ({
                        ...el,
                        id: el.id || 'el_' + Date.now() + '_' + i,
                        style: el.style || { fontFamily: 'Courier New', fontSize: 10, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                    }));
                },

                get selectedElement() {
                    return this.elements.find(el => el.id === this.selectedId) || null;
                },

                get paperSizeLabel() {
                    const size = this.paperSizes.find(s => s[0] === this.paperSize);
                    return size ? size[1] : this.paperSize;
                },

                get sheetStyle() {
                    const mm = this.paperSize === 'a4' ? 210 : 72;
                    const height = this.paperSize === 'a4' ? 297 : 'auto';
                    return `width: ${mm}mm; height: ${height === 'auto' ? 'auto' : height + 'mm'}; transform: scale(${this.zoom}); transform-origin: top left;`;
                },

                get zoomPercent() {
                    return Math.round(this.zoom * 100);
                },

                get filteredCategories() {
                    const term = this.search.toLowerCase().trim();
                    if (!term) return this.variables;
                    return this.variables.map(cat => ({
                        ...cat,
                        variables: cat.variables.filter(v =>
                            v.label.toLowerCase().includes(term) ||
                            v.id.toLowerCase().includes(term) ||
                            (v.preview && v.preview.toLowerCase().includes(term))
                        )
                    })).filter(cat => cat.variables.length > 0);
                },

                get layoutElements() {
                    return [
                        { id: 'divider', label: 'Divider Line', type: 'divider' },
                        { id: 'spacer', label: 'Spacer', type: 'spacer' },
                        { id: 'text', label: 'Static Text', type: 'text' },
                    ];
                },

                defaultLayoutFor(paperSize) {
                    const width = paperSize === 'a4' ? 210 : 72;
                    return [
                        {
                            id: 'el_title',
                            type: 'text',
                            variable: null,
                            content: 'INVOICE',
                            x: width / 2 - 20,
                            y: 4,
                            width: 40,
                            height: 8,
                            style: { fontFamily: 'Courier New', fontSize: 14, fontWeight: 'bold', color: '#000000', textAlign: 'center' },
                        },
                        {
                            id: 'el_business',
                            type: 'variable',
                            variable: 'business_name',
                            content: null,
                            x: 2,
                            y: 14,
                            width: width - 4,
                            height: 6,
                            style: { fontFamily: 'Courier New', fontSize: 11, fontWeight: 'bold', color: '#000000', textAlign: 'left' },
                        },
                        {
                            id: 'el_invoice_no',
                            type: 'variable',
                            variable: 'invoice_number',
                            content: null,
                            x: 2,
                            y: 22,
                            width: width - 4,
                            height: 5,
                            style: { fontFamily: 'Courier New', fontSize: 10, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                        },
                        {
                            id: 'el_total',
                            type: 'variable',
                            variable: 'total',
                            content: null,
                            x: 2,
                            y: 100,
                            width: width - 4,
                            height: 6,
                            style: { fontFamily: 'Courier New', fontSize: 11, fontWeight: 'bold', color: '#000000', textAlign: 'left' },
                        },
                    ];
                },

                changePaperSize() {
                    // Recalculate positions to fit new width
                    const oldWidth = this.paperSize === 'a4' ? 72 : 210;
                    const newWidth = this.paperSize === 'a4' ? 210 : 72;
                    const scale = newWidth / oldWidth;

                    this.elements = this.elements.map(el => ({
                        ...el,
                        x: Math.round(el.x * scale * 100) / 100,
                        width: Math.round(el.width * scale * 100) / 100,
                    }));
                },

                // ── Palette Drag & Drop ──
                paletteDragStart(event, item) {
                    this.draggedItem = item;
                    this.draggedType = item.type === 'items_table' || item.type === 'divider' || item.type === 'spacer' || item.type === 'text' ? 'element' : 'variable';
                    event.dataTransfer.setData('text/plain', JSON.stringify(item));
                    event.dataTransfer.effectAllowed = 'copy';
                    setTimeout(() => { /* allow drag image */ }, 0);
                },

                paletteMouseDown(item) {
                    this.draggedItem = item;
                    this.draggedType = item.type === 'items_table' || item.type === 'divider' || item.type === 'spacer' || item.type === 'text' ? 'element' : 'variable';
                },

                paletteMouseMove(event) {
                    if (!this.draggedItem) return;
                    // Start a native drag after a small move threshold
                },

                paletteMouseUp() {
                    // Don't clear yet - let native drag handle it
                },

                paletteDragEnd() {
                    this.draggedItem = null;
                    this.draggedType = null;
                    this.dropTarget = null;
                },

                canvasDragOver(event) {
                    event.preventDefault();
                    if (!this.draggedItem) return;

                    const rect = event.currentTarget.getBoundingClientRect();
                    const canvasEl = this.$refs.canvasWrapper;
                    const sheet = canvasEl.querySelector('.canvas-sheet');
                    if (!sheet) return;

                    const sheetRect = sheet.getBoundingClientRect();
                    const scale = this.zoom;

                    // Calculate position relative to sheet top-left, in mm
                    const clientX = event.clientX;
                    const clientY = event.clientY;

                    // Convert client coords to sheet coords (accounting for zoom and scroll)
                    const wrapperRect = canvasEl.getBoundingClientRect();
                    const scrollLeft = canvasEl.scrollLeft;
                    const scrollTop = canvasEl.scrollTop;

                    const xPx = (clientX - sheetRect.left + scrollLeft) / scale;
                    const yPx = (clientY - sheetRect.top + scrollTop) / scale;

                    // Convert px to mm (1mm = 3.779528px at 96dpi)
                    const mmPerPx = 0.264583;
                    let xMm = xPx * mmPerPx;
                    let yMm = yPx * mmPerPx;

                    // Determine element size
                    let w = 40, h = 6;
                    if (this.draggedType === 'element') {
                        if (this.draggedItem.type === 'items_table') { w = 60; h = 40; }
                        else if (this.draggedItem.type === 'divider') { w = 60; h = 2; }
                        else if (this.draggedItem.type === 'spacer') { w = 10; h = 10; }
                        else if (this.draggedItem.type === 'text') { w = 40; h = 6; }
                    } else {
                        w = 50; h = 6;
                    }

                    // Snap to grid
                    xMm = Math.round(xMm * 2) / 2;
                    yMm = Math.round(yMm * 2) / 2;

                    // Clamp to sheet bounds
                    const sheetW = this.paperSize === 'a4' ? 210 : 72;
                    if (xMm < 0) xMm = 0;
                    if (xMm + w > sheetW) xMm = sheetW - w;
                    if (yMm < 0) yMm = 0;

                    this.dropTarget = { x: xMm, y: yMm, w, h };
                },

                canvasDrop(event) {
                    event.preventDefault();
                    if (!this.draggedItem) return;

                    const x = this.dropTarget?.x ?? 0;
                    const y = this.dropTarget?.y ?? 0;
                    const w = this.dropTarget?.w ?? 40;
                    const h = this.dropTarget?.h ?? 6;

                    let newEl;
                    if (this.draggedType === 'variable') {
                        newEl = {
                            id: 'el_' + Date.now(),
                            type: 'variable',
                            variable: this.draggedItem.id,
                            content: null,
                            x, y, w, h,
                            style: { fontFamily: 'Courier New', fontSize: 10, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                        };
                    } else {
                        if (this.draggedItem.type === 'text') {
                            newEl = {
                                id: 'el_' + Date.now(),
                                type: 'text',
                                variable: null,
                                content: 'New Text',
                                x, y, w, h,
                                style: { fontFamily: 'Courier New', fontSize: 10, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                            };
                        } else if (this.draggedItem.type === 'divider') {
                            newEl = {
                                id: 'el_' + Date.now(),
                                type: 'divider',
                                variable: null,
                                content: null,
                                x, y, w, h,
                                style: { fontFamily: 'Courier New', fontSize: 10, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                            };
                        } else if (this.draggedItem.type === 'spacer') {
                            newEl = {
                                id: 'el_' + Date.now(),
                                type: 'spacer',
                                variable: null,
                                content: null,
                                x, y, w, h,
                                style: {},
                            };
                        } else if (this.draggedItem.type === 'items_table') {
                            newEl = {
                                id: 'el_' + Date.now(),
                                type: 'items_table',
                                variable: null,
                                content: null,
                                x, y, w, h,
                                style: { fontFamily: 'Courier New', fontSize: 9, fontWeight: 'normal', color: '#000000', textAlign: 'left' },
                            };
                        } else if (this.draggedItem.type === 'image' || this.draggedItem.id === 'logo') {
                            newEl = {
                                id: 'el_' + Date.now(),
                                type: 'image',
                                variable: 'logo',
                                content: null,
                                x, y, w: 30, h: 12,
                                style: {},
                            };
                        }
                    }

                    if (newEl) {
                        this.elements.push(newEl);
                        this.selectedId = newEl.id;
                    }

                    this.draggedItem = null;
                    this.draggedType = null;
                    this.dropTarget = null;
                },

                // ── Canvas Element Drag ──
                selectElement(id, event) {
                    if (event?.button === 2) return; // right click
                    this.selectedId = id;
                    event?.stopPropagation();
                },

                clearSelection() {
                    this.selectedId = null;
                },

                handleElementDrag(event) {
                    const el = this.selectedElement;
                    if (!el || !this.selectedId) return;

                    // If left mouse button not pressed, stop
                    if (event.buttons !== 1) {
                        this.stopDrag();
                        return;
                    }

                    // Start dragging on first move
                    if (!this.canvasDragStart) {
                        this.canvasDragStart = { x: event.clientX, y: event.clientY };
                        this.canvasDragOrigin = { x: el.x, y: el.y };
                    }

                    const dx = (event.clientX - this.canvasDragStart.x) / this.zoom * 0.264583;
                    const dy = (event.clientY - this.canvasDragStart.y) / this.zoom * 0.264583;

                    el.x = Math.round((this.canvasDragOrigin.x + dx) * 100) / 100;
                    el.y = Math.round((this.canvasDragOrigin.y + dy) * 100) / 100;

                    this.updateElement();
                    event.preventDefault();
                },

                stopDrag() {
                    this.canvasDragStart = null;
                    this.canvasDragOrigin = null;
                },

                startResize(event, el, handle, target) {
                    event.preventDefault();
                    event.stopPropagation();
                    const elData = this.elements.find(e => e.id === el.id);
                    if (!elData) return;

                    this.selectedId = el.id;

                    const state = {
                        resizing: true,
                        resizeHandle: handle,
                        resizeStartX: event.clientX,
                        resizeStartY: event.clientY,
                        resizeStartW: elData.width,
                        resizeStartH: elData.height,
                        resizeStartXpos: elData.x,
                        resizeStartYpos: elData.y,
                    };

                    // Store in a way the mousemove can access
                    this._resizeState = state;

                    const onMove = (e) => {
                        if (!this._resizeState || !this._resizeState.resizing) return;
                        const s = this._resizeState;
                        const dx = (e.clientX - s.resizeStartX) / this.zoom * 0.264583;
                        const dy = (e.clientY - s.resizeStartY) / this.zoom * 0.264583;

                        const sheetW = this.paperSize === 'a4' ? 210 : 72;

                        let newW = s.resizeStartW;
                        let newH = s.resizeStartH;
                        let newX = s.resizeStartXpos;
                        let newY = s.resizeStartYpos;

                        if (handle.includes('e')) newW = Math.max(10, s.resizeStartW + dx);
                        if (handle.includes('w')) {
                            newW = Math.max(10, s.resizeStartW - dx);
                            newX = s.resizeStartXpos + dx;
                        }
                        if (handle.includes('s')) newH = Math.max(6, s.resizeStartH + dy);
                        if (handle.includes('n')) {
                            newH = Math.max(6, s.resizeStartH - dy);
                            newY = s.resizeStartYpos + dy;
                        }

                        // Clamp
                        if (newX < 0) { newW += newX; newX = 0; }
                        if (newX + newW > sheetW) newW = sheetW - newX;
                        if (newY < 0) newY = 0;

                        elData.width = Math.round(newW * 100) / 100;
                        elData.height = Math.round(newH * 100) / 100;
                        elData.x = Math.round(newX * 100) / 100;
                        elData.y = Math.round(newY * 100) / 100;

                        this.updateElement();
                    };

                    const onUp = () => {
                        document.removeEventListener('mousemove', onMove);
                        document.removeEventListener('mouseup', onUp);
                        this._resizeState = null;
                    };

                    document.addEventListener('mousemove', onMove);
                    document.addEventListener('mouseup', onUp);
                },

                // ── Element Operations ──
                updateElement() {
                    // Reactivity trigger - Alpine watches the elements array
                    const el = this.selectedElement;
                    if (!el) return;
                    // Force notification by touching the object
                    const idx = this.elements.findIndex(e => e.id === el.id);
                    if (idx >= 0) {
                        this.elements[idx] = { ...el };
                    }
                },

                deleteElement(id) {
                    this.elements = this.elements.filter(el => el.id !== id);
                    if (this.selectedId === id) this.selectedId = null;
                },

                duplicateElement(id) {
                    const el = this.elements.find(e => e.id === id);
                    if (!el) return;
                    const copy = {
                        ...el,
                        id: 'el_' + Date.now(),
                        x: el.x + 5,
                        y: el.y + 5,
                    };
                    this.elements.push(copy);
                    this.selectedId = copy.id;
                },

                resolveElementContent(el) {
                    if (el.type === 'text' && el.content) return el.content;
                    if (el.type === 'variable') {
                        const v = this.variables.flatMap(c => c.variables).find(v => v.id === el.variable);
                        return v ? v.preview || el.variable : el.variable;
                    }
                    if (el.type === 'image') return '[Logo]';
                    if (el.type === 'divider') return '';
                    if (el.type === 'spacer') return '';
                    if (el.type === 'items_table') return '[Items]';
                    return el.content || el.variable || '';
                },

                elementStyle(el) {
                    const s = el.style || {};
                    let css = `
                        left: ${el.x}mm;
                        top: ${el.y}mm;
                        width: ${el.width}mm;
                        height: ${el.height}mm;
                    `;
                    if (s.fontFamily) css += `font-family: ${s.fontFamily}, monospace; `;
                    if (s.fontSize) css += `font-size: ${s.fontSize}px; `;
                    if (s.fontWeight) css += `font-weight: ${s.fontWeight}; `;
                    if (s.color) css += `color: ${s.color}; `;
                    if (s.textAlign) css += `text-align: ${s.textAlign}; `;
                    if (el.type === 'divider') {
                        css += `border-bottom: 1px solid #000; display: flex; align-items: flex-end;`;
                    }
                    if (el.type === 'items_table') {
                        css += `border: 1px solid #ccc; font-size: 8px;`;
                    }
                    return css.trim();
                },

                // ── Save ──
                async saveLayout() {
                    const payload = {
                        layout: JSON.stringify(this.elements),
                        paper_size: this.paperSize,
                    };

                    const btn = this.$refs.saveBtn;
                    const original = btn.innerHTML;

                    try {
                        btn.innerHTML = '<i class="fas fa-save fa-spin"></i> Saving...';
                        btn.disabled = true;

                        const response = await fetch('{{ route('custom-invoice-templates.update-layout', $record) }}', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            body: JSON.stringify(payload),
                        });

                        if (response.ok) {
                            btn.innerHTML = '<i class="fas fa-check"></i> Saved';
                            btn.classList.replace('bg-green-600', 'bg-green-500');
                            setTimeout(() => {
                                btn.innerHTML = original;
                                btn.classList.replace('bg-green-500', 'bg-green-600');
                                btn.disabled = false;
                            }, 1500);
                        } else {
                            btn.innerHTML = original;
                            btn.disabled = false;
                            alert('Failed to save design.');
                        }
                    } catch (e) {
                        btn.innerHTML = original;
                        btn.disabled = false;
                        alert('Error saving design: ' + e.message);
                    }
                },

                previewInvoice() {
                    const url = '{{ route('custom-invoice-templates.preview', $record) }}';
                    window.open(url, '_blank');
                },

                zoomIn() {
                    this.zoom = Math.min(2, this.zoom + 0.25);
                },

                zoomOut() {
                    this.zoom = Math.max(0.5, this.zoom - 0.25);
                },
            };
        }
    </script>

</body>
</html>
