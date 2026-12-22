<template>
    <div
        @click="toggleBackground"
        @keydown.esc="closeDetails"
        :class="[
            upload && 'upload-card cursor-pointer',
            compact ? 'compact-card rounded-lg' : 'rounded-xl p-3 transition-all duration-200',
            isUnresolvedTag(tag)
                ? 'bg-amber-500/10 border border-amber-500/30 border-l-4 border-l-amber-400'
                : 'bg-gradient-to-r from-white/[0.08] to-white/[0.03] border border-white/15 hover:border-emerald-500/30',
        ]"
    >
        <!-- Row 1: Tag name, quantity, actions -->
        <div :class="compact ? 'compact-controls' : 'tag-controls flex items-center gap-2'">
            <button
                v-if="upload"
                ref="disclosure"
                type="button"
                class="disclosure flex items-center flex-1 text-left text-white gap-2 min-w-0"
                :aria-expanded="showDetails"
                :aria-controls="panelId"
                @click="showDetails = !showDetails"
            >
                <ChevronRightIcon class="size-5 shrink-0 text-emerald-300" :class="{ 'rotate-90': showDetails }" />
                <span class="min-w-0 break-words">
                    <span class="font-semibold">{{ tagDisplay }}</span>
                    <span v-if="tag.custom" class="text-amber-300 text-xs"> · {{ $t('Custom') }}</span>
                    <span v-if="selectedTypeName" class="text-emerald-300 text-xs"> · {{ selectedTypeName }}</span>
                    <span v-if="extrasLabel && !showDetails" class="block text-xs text-slate-300">{{
                        extrasLabel
                    }}</span>
                </span>
            </button>
            <template v-else>
                <!-- Custom tag badge -->
                <span
                    v-if="tag.custom && !compact"
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold bg-amber-500/20 text-amber-300 border border-amber-500/30 flex-shrink-0"
                >
                    Custom
                </span>

                <!-- Tag name -->
                <span
                    class="tag-name text-white font-semibold min-w-0"
                    :class="{ truncate: !compact || !showDetails }"
                    :title="tagDisplay"
                >
                    {{ tagDisplay
                    }}<span v-if="compact && selectedTypeName" class="text-emerald-300"> · {{ selectedTypeName }}</span>
                </span>

                <!-- Type badge (when type is selected) -->
                <span
                    v-if="selectedTypeName && !compact"
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium bg-emerald-500/30 text-white border border-emerald-400/50 flex-shrink-0"
                >
                    {{ selectedTypeName }}
                </span>

                <!-- Spacer -->
                <div v-if="!compact" class="flex-1 min-w-0"></div>
            </template>

            <!-- Quantity controls -->
            <div class="quantity-controls flex items-center gap-0.5 flex-shrink-0 bg-white/5 rounded-lg p-0.5">
                <button
                    @click="decreaseQuantity"
                    :disabled="tag.quantity <= 1"
                    aria-label="Decrease quantity"
                    class="w-9 h-9 rounded-md hover:bg-white/10 disabled:opacity-20 disabled:cursor-not-allowed transition-colors flex items-center justify-center"
                >
                    <span class="text-white/70 text-sm font-bold">-</span>
                </button>

                <input
                    type="number"
                    v-model.number="localQuantity"
                    @blur="commitQuantity"
                    @keydown.enter="commitQuantity"
                    inputmode="numeric"
                    min="1"
                    :max="quantityLimit(tag.quantity)"
                    aria-label="Quantity"
                    class="w-10 h-9 text-center bg-transparent text-white text-sm font-bold tabular-nums focus:outline-none"
                />

                <button
                    @click="increaseQuantity"
                    :disabled="tag.quantity >= 100"
                    aria-label="Increase quantity"
                    class="w-9 h-9 rounded-md hover:bg-white/10 disabled:opacity-20 disabled:cursor-not-allowed transition-colors flex items-center justify-center"
                >
                    <span class="text-white/70 text-sm font-bold">+</span>
                </button>
            </div>

            <!-- Picked up toggle (tri-state button) -->
            <button
                @click="cyclePickedUp"
                aria-label="Picked up status"
                :class="[
                    'px-3 py-2 rounded-lg text-xs font-semibold transition-all duration-150 flex-shrink-0 flex items-center gap-1',
                    tag.pickedUp === true
                        ? 'bg-emerald-500/25 text-emerald-300 ring-1 ring-emerald-500/40'
                        : tag.pickedUp === false
                          ? 'bg-orange-500/20 text-orange-300 ring-1 ring-orange-500/30'
                          : 'bg-white/5 text-white/40 ring-1 ring-white/10 hover:ring-white/20',
                ]"
            >
                <span v-if="tag.pickedUp === true">Picked up</span>
                <span v-else-if="tag.pickedUp === false">Still there</span>
                <span v-else>Unknown</span>
            </button>

            <span v-if="compact" class="truncate text-xs text-slate-300" :title="extrasLabel">{{ extrasLabel }}</span>

            <!-- Add details button -->
            <button
                v-if="!upload"
                @click="showDetails ? (showDetails = false) : openDetails()"
                :aria-expanded="showDetails"
                :aria-label="compact ? (showDetails ? 'Close details' : 'Edit details') : undefined"
                class="px-3 py-2 text-xs font-medium text-emerald-400/70 hover:text-emerald-300 hover:bg-emerald-500/10 rounded-lg transition-colors flex-shrink-0 border border-transparent hover:border-emerald-500/20"
            >
                <template v-if="compact">{{ showDetails ? 'Done' : 'Details' }}</template>
                <template v-else>{{ showDetails ? 'Hide tagging menu' : '+ Add more tags' }}</template>
            </button>

            <!-- Remove button -->
            <button
                @click="$emit('remove')"
                aria-label="Remove tag"
                title="Remove tag"
                class="w-9 h-9 flex items-center justify-center text-white/20 hover:text-red-400 hover:bg-red-500/10 rounded-lg transition-colors flex-shrink-0"
            >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- XP + Type pills (single row) -->
        <div
            v-if="!compact || showDetails"
            class="flex items-center gap-2 mt-2 pt-2 border-t border-white/5 text-xs min-w-0"
            :class="{ 'flex-wrap': compact }"
        >
            <span class="text-emerald-400 font-bold bg-emerald-500/10 px-1.5 py-0.5 rounded flex-shrink-0"
                >+{{ tagXp }} XP</span
            >
            <span v-if="!props.availableTypes.length" class="text-white/30 truncate">{{ tagBreakdown }}</span>
            <div class="flex-1 min-w-0"></div>
            <div
                v-if="props.availableTypes.length > 0"
                :class="{ 'flex-wrap': compact }"
                class="flex items-center gap-1 min-w-0 overflow-x-auto scrollbar-hide"
            >
                <button
                    v-for="t in props.availableTypes"
                    :key="t.id"
                    @click="setType(tag.typeId === t.id ? null : t.id)"
                    :class="[
                        'px-2.5 py-1 rounded-lg text-xs font-medium transition-colors border whitespace-nowrap flex-shrink-0',
                        tag.typeId === t.id
                            ? 'bg-emerald-500/30 text-white border-emerald-400/50 ring-1 ring-emerald-400/30'
                            : 'bg-white/5 text-white/40 border-white/10 hover:bg-white/10',
                    ]"
                >
                    {{ formatKey(t.key) }}
                </button>
            </div>
        </div>

        <div :id="upload ? panelId : undefined" :class="upload ? 'cursor-auto' : 'contents'" data-tag-details>
            <!-- Suggested materials (quick-add chips) -->
            <div
                v-if="showDetails && unusedSuggestedMaterials.length > 0"
                class="flex items-center gap-1 mt-3"
                :class="{ 'flex-wrap': upload }"
            >
                <div class="flex-1 min-w-0"></div>
                <span class="text-[10px] text-white/30 mr-1 flex-shrink-0">{{
                    unusedSuggestedMaterials.length > 1 ? 'Materials:' : 'Material:'
                }}</span>
                <button
                    v-for="m in unusedSuggestedMaterials"
                    :key="'sm-' + m.id"
                    @click="quickAddMaterial(m)"
                    class="px-2 py-0.5 rounded-lg text-[11px] font-medium transition-colors border bg-cyan-500/10 text-cyan-400/70 border-cyan-500/20 hover:bg-cyan-500/20 hover:text-cyan-300"
                >
                    + {{ formatKey(m.key) }}
                </button>
            </div>

            <!-- Line 2: Detail badges (when panel closed and has details) -->
            <div
                v-if="!upload && !compact && !showDetails && hasDetails"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-2 pt-2 border-t border-white/10"
            >
                <div v-if="tag.brands?.length" class="flex items-center gap-1">
                    <span class="text-white/40 text-xs">Brands:</span>
                    <span
                        v-for="brand in tag.brands"
                        :key="'b-' + brand.id"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-purple-500/20 text-purple-300 rounded text-xs border border-purple-500/20"
                    >
                        {{ translateTag(brand.key, 'brands') }}
                        <button
                            @click="removeBrand(brand)"
                            aria-label="Remove brand"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                </div>
                <div v-if="tag.materials?.length" class="flex items-center gap-1">
                    <span class="text-white/40 text-xs">Materials:</span>
                    <span
                        v-for="material in tag.materials"
                        :key="'m-' + material.id"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-cyan-500/20 text-cyan-300 rounded text-xs border border-cyan-500/20"
                    >
                        {{ translateTag(material.key, 'material') }}
                        <button
                            @click="removeMaterial(material)"
                            aria-label="Remove material"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                </div>
                <div v-if="tag.customTags?.length" class="flex items-center gap-1">
                    <span class="text-white/40 text-xs">Custom:</span>
                    <span
                        v-for="custom in tag.customTags"
                        :key="'c-' + custom"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-amber-500/20 text-amber-300 rounded text-xs border border-amber-500/20"
                    >
                        {{ custom }}
                        <button
                            @click="removeCustom(custom)"
                            aria-label="Remove custom tag"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                </div>
            </div>

            <!-- Detail inputs section (collapsible) -->
            <div v-if="showDetails" class="space-y-2 pt-3 mt-3 border-t border-white/10">
                <!-- Hint text -->
                <p v-if="!hasDetails && !compact" class="text-xs text-white/40 mb-2">
                    Add brands, materials or custom tags here. Use the main search for another object.
                </p>

                <!-- Current details with remove capability -->
                <div v-if="hasDetails" class="flex flex-wrap gap-1 mb-2">
                    <span
                        v-for="brand in tag.brands"
                        :key="'b-' + brand.id"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-purple-500/20 text-purple-300 rounded text-xs border border-purple-500/20"
                    >
                        {{ translateTag(brand.key, 'brands') }}
                        <button
                            @click="removeBrand(brand)"
                            aria-label="Remove brand"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                    <span
                        v-for="material in tag.materials"
                        :key="'m-' + material.id"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-cyan-500/20 text-cyan-300 rounded text-xs border border-cyan-500/20"
                    >
                        {{ translateTag(material.key, 'material') }}
                        <button
                            @click="removeMaterial(material)"
                            aria-label="Remove material"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                    <span
                        v-for="custom in tag.customTags"
                        :key="'c-' + custom"
                        class="inline-flex items-center gap-1 px-2 py-0.5 bg-amber-500/20 text-amber-300 rounded text-xs border border-amber-500/20"
                    >
                        {{ custom }}
                        <button
                            @click="removeCustom(custom)"
                            aria-label="Remove custom tag"
                            class="hover:text-red-300 transition-colors"
                        >
                            ×
                        </button>
                    </span>
                </div>

                <!-- Add Brands -->
                <div class="relative">
                    <UnifiedTagSearch
                        ref="brandSearchRef"
                        v-model="brandQuery"
                        :tags="brandsForSelect"
                        placeholder="Add brand..."
                        custom-tag-label="Create custom brand tag:"
                        @tag-selected="addBrand"
                        @custom-tag="addCustomFromBrand"
                        :autofocus="!compact && !upload"
                        class="detail-select"
                    />
                </div>

                <!-- Add Materials -->
                <div class="relative">
                    <UnifiedTagSearch
                        ref="materialSearchRef"
                        v-model="materialQuery"
                        :tags="materialsForSelect"
                        placeholder="Add material..."
                        custom-tag-label="Create custom material tag:"
                        @tag-selected="addMaterial"
                        @custom-tag="addCustomFromMaterial"
                        :autofocus="!compact && !upload"
                        class="detail-select"
                    />
                </div>

                <!-- Add Custom Tags -->
                <input
                    v-model="customTagInput"
                    @keydown.enter="addCustomTag"
                    placeholder="Custom tag (press Enter)"
                    class="w-full px-3 py-2 bg-white/5 border border-white/10 rounded-lg text-white text-sm placeholder-white/30 focus:outline-none focus:border-emerald-500/50"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ChevronRightIcon } from '@heroicons/vue/24/outline';
import { isUnresolvedTag } from '@/composables/tagging/catalogue';
import { quantityLimit } from '@/composables/tagging/useTagEdits';
import { formatKey, typeLabel } from '@/composables/tagging/useTagSearch';
import { ref, computed, watch, nextTick } from 'vue';
import { useI18n } from 'vue-i18n';
import UnifiedTagSearch from './UnifiedTagSearch.vue';
import { calculateTagXp, getTagBreakdownParts } from '@/composables/tagging/xpCalculator';

const { t } = useI18n();

const props = defineProps({
    compact: Boolean,
    upload: Boolean,
    expanded: Boolean,
    tag: {
        type: Object,
        required: true,
    },
    brands: {
        type: Array,
        default: () => [],
    },
    materials: {
        type: Array,
        default: () => [],
    },
    availableTypes: {
        type: Array,
        default: () => [],
    },
    suggestedMaterials: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits([
    'expand',
    'update-quantity',
    'set-picked-up',
    'set-type',
    'add-detail',
    'remove-detail',
    'remove',
]);

const disclosure = ref(null);
const panelId = computed(() => 'upload-tag-' + props.tag.id);
function toggleBackground(event) {
    if (!props.upload || event.target.closest('button, input, a, .quantity-controls, [data-tag-details]')) return;
    showDetails.value = !showDetails.value;
}
function closeDetails(event) {
    if (!props.upload || !showDetails.value || event.defaultPrevented || event.isComposing) return;
    event.preventDefault();
    showDetails.value = false;
    disclosure.value.focus();
}
const localDetails = ref(false);
const showDetails = computed({
    get: () => (props.compact || props.upload ? props.expanded : localDetails.value),
    set: (value) => {
        if (props.compact || props.upload) emit('expand', value);
        else localDetails.value = value;
    },
});
const brandQuery = ref('');
const materialQuery = ref('');
const customTagInput = ref('');

const brandSearchRef = ref(null);
const materialSearchRef = ref(null);

// Open details panel and focus brand input
const openDetails = () => {
    showDetails.value = true;
    if (props.compact) return;
    // Double nextTick ensures Headless UI Combobox is fully mounted
    nextTick(() =>
        nextTick(() => {
            brandSearchRef.value?.$el?.querySelector('input')?.focus();
        })
    );
};

// Local quantity with sync to prop
const localQuantity = ref(props.tag.quantity);
watch(
    () => props.tag.quantity,
    (val) => {
        localQuantity.value = val;
    }
);

const commitQuantity = () => {
    // A saved quantity can predate the editor limit. Blur alone must leave it intact.
    if (localQuantity.value === props.tag.quantity) return;
    let val = localQuantity.value;
    if (val === null || val === '' || isNaN(val)) {
        val = 1;
    }
    val = Math.max(1, Math.min(quantityLimit(props.tag.quantity), Math.floor(val)));
    localQuantity.value = val;
    emit('update-quantity', val);
};

// Picked up tri-state cycle: null → true → false → null
const cyclePickedUp = () => {
    let next;
    if (props.tag.pickedUp === null || props.tag.pickedUp === undefined) {
        next = true;
    } else if (props.tag.pickedUp === true) {
        next = false;
    } else {
        next = null;
    }
    emit('set-picked-up', next);
};

// Type pill handler
const setType = (value) => {
    emit('set-type', value ?? null);
};

// Convert brands array to format expected by UnifiedTagSearch
const brandsForSelect = computed(() =>
    props.brands.map((b) => ({
        id: `brand-${b.id}`,
        key: b.key,
        type: 'brand',
        raw: b,
    }))
);

// Convert materials array to format expected by UnifiedTagSearch
const materialsForSelect = computed(() =>
    props.materials.map((m) => ({
        id: `mat-${m.id}`,
        key: m.key,
        type: 'material',
        raw: m,
    }))
);

const translateTag = (key, i18nPrefix) => {
    const path = `litter.${i18nPrefix}.${key}`;
    const translated = t(path);
    return translated !== path ? translated : formatKey(key);
};

const tagDisplay = computed(() => {
    if (props.tag.custom) {
        return props.tag.key;
    } else if (props.tag.type === 'brand-only') {
        return `Brand: ${translateTag(props.tag.brand.key, 'brands')}`;
    } else if (props.tag.type === 'material-only') {
        return `Material: ${translateTag(props.tag.material.key, 'material')}`;
    } else if (props.tag.object) {
        const objName = formatKey(props.tag.object.key);
        const catName = props.tag.categoryKey ? formatKey(props.tag.categoryKey) : null;
        return catName ? `${objName} \u00B7 ${catName}` : objName;
    }
    return 'Unknown tag';
});

const extrasLabel = computed(() =>
    [
        ...(props.tag.brands ?? []).map(
            (b) => translateTag(b.key, 'brands') + (b.quantity > 1 ? ' ×' + b.quantity : '')
        ),
        ...(props.tag.materials ?? []).map((m) => translateTag(m.key, 'material')),
        ...(props.tag.customTags ?? []),
    ].join(' · ')
);

const selectedTypeName = computed(() => typeLabel(props.tag, t));

const tagXp = computed(() => calculateTagXp(props.tag));
const tagBreakdown = computed(() => getTagBreakdownParts(props.tag).join(' \u00B7 '));

// Suggested materials not yet added to this tag
const unusedSuggestedMaterials = computed(() => {
    const addedKeys = new Set((props.tag.materials || []).map((m) => m.key));
    return props.suggestedMaterials.filter((m) => !addedKeys.has(m.key));
});

const quickAddMaterial = (material) => {
    emit('add-detail', { type: 'material', value: material });
};

const hasDetails = computed(() =>
    Boolean(props.tag.brands?.length || props.tag.materials?.length || props.tag.customTags?.length)
);

const increaseQuantity = () => {
    if (localQuantity.value < 100) {
        localQuantity.value++;
        emit('update-quantity', localQuantity.value);
    }
};

const decreaseQuantity = () => {
    if (localQuantity.value > 1) {
        localQuantity.value--;
        emit('update-quantity', localQuantity.value);
    }
};

const addBrand = (selected) => {
    if (selected?.raw) {
        emit('add-detail', {
            type: 'brand',
            value: selected.raw,
        });
        brandQuery.value = '';
        // Move focus to materials input
        nextTick(() => {
            materialSearchRef.value?.$el?.querySelector('input')?.focus();
        });
    }
};

const addMaterial = (selected) => {
    if (selected?.raw) {
        emit('add-detail', {
            type: 'material',
            value: selected.raw,
        });
        materialQuery.value = '';
    }
};

const addCustomFromBrand = (customTag) => {
    const value = customTag?.key?.trim().replace(/\s+/g, ' ').slice(0, 64);
    if (value) {
        emit('add-detail', {
            type: 'custom',
            value: `brand:${value}`,
        });
        brandQuery.value = '';
    }
};

const addCustomFromMaterial = (customTag) => {
    const value = customTag?.key?.trim().replace(/\s+/g, ' ').slice(0, 64);
    if (value) {
        emit('add-detail', {
            type: 'custom',
            value: `material:${value}`,
        });
        materialQuery.value = '';
    }
};

const addCustomTag = () => {
    const value = customTagInput.value.trim().replace(/\s+/g, ' ').slice(0, 64);
    if (value) {
        emit('add-detail', {
            type: 'custom',
            value: value,
        });
        customTagInput.value = '';
    }
};

// Remove functions
const removeBrand = (brand) => {
    emit('remove-detail', { type: 'brand', value: brand });
};

const removeMaterial = (material) => {
    emit('remove-detail', { type: 'material', value: material });
};

const removeCustom = (custom) => {
    emit('remove-detail', { type: 'custom', value: custom });
};
</script>

<style scoped>
.upload-card {
    container-type: inline-size;
}
.upload-card .tag-controls {
    flex-wrap: wrap;
}
.upload-card .disclosure {
    min-height: 36px;
    overflow-wrap: anywhere;
}
.upload-card :deep([role='listbox']) {
    position: relative;
    max-height: 12rem;
}
@container (max-width: 390px) {
    .upload-card .disclosure {
        flex-basis: 100%;
    }
    .upload-card .tag-controls > button:last-child {
        margin-left: auto;
    }
}

.compact-card {
    padding: 8px 10px;
    overflow-wrap: anywhere;
}
.compact-controls {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 5px 8px;
}
.compact-controls .tag-name {
    grid-column: 1 / 3;
    font-size: 14px;
}
.compact-controls .quantity-controls {
    grid-column: 3 / -1;
    justify-self: end;
}
.compact-controls .quantity-controls button {
    width: 26px;
    height: 26px;
}
.compact-controls .quantity-controls input {
    height: 26px;
    width: 36px;
    appearance: textfield;
}
.compact-controls input::-webkit-inner-spin-button {
    appearance: none;
}
.compact-controls > button {
    padding: 4px 8px;
    height: 26px;
}
.compact-controls > button:last-child {
    padding: 0;
    width: 26px;
    color: #94a3b8;
}
.compact-controls > button:last-child:hover {
    color: #fca5a5;
}
.compact-controls > button[aria-expanded] {
    color: #6ee7b7;
}
.compact-controls > button[aria-label='Picked up status']:not(.text-emerald-300):not(.text-orange-300) {
    color: #cbd5e1;
}
@media (max-height: 660px) {
    .compact-card {
        padding: 4px 8px;
    }
    .compact-controls {
        row-gap: 2px;
    }
    .compact-controls .quantity-controls button,
    .compact-controls .quantity-controls input {
        height: 22px;
    }
    .compact-controls > button {
        height: 24px;
    }
}
.compact-card :deep([role='listbox']) {
    position: relative;
    max-height: 12rem;
}

:deep(.detail-select input) {
    padding: 0.5rem 0.75rem;
    font-size: 0.875rem;
}

.scrollbar-hide {
    -ms-overflow-style: none;
    scrollbar-width: none;
}

.scrollbar-hide::-webkit-scrollbar {
    display: none;
}
</style>
