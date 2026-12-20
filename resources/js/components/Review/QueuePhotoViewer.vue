<template>
    <section class="min-w-0 min-h-0 flex flex-col bg-[#0b111c]" :aria-label="$t('Review photo')">
        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm text-slate-400">
            <div class="flex items-center min-w-0 flex-1 basis-36 gap-3">
                <a
                    v-if="url"
                    :href="url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="`Open photo #${photo.id} on the map in a new tab`"
                    class="inline-flex items-center gap-1.5 font-semibold text-sky-300 hover:underline whitespace-nowrap"
                >
                    <MapPinIcon class="size-4" />{{ $t('Photo') }} #{{ photo.id
                    }}<ArrowTopRightOnSquareIcon class="size-4" />
                </a>
                <template v-else>
                    <span class="text-white whitespace-nowrap">{{ $t('Photo') }} #{{ photo.id }}</span>
                    <span v-if="showMap" class="truncate">{{ $t('Location unavailable') }}</span>
                </template>
                <span v-if="photo.country_relation" class="truncate border-l border-slate-700 pl-3">
                    {{ photo.country_relation.country }}
                </span>
            </div>
            <div class="viewer-tools">
                <template v-if="magnifier.enabled">
                    <div
                        v-for="(option, key) in lensControls"
                        :key="key"
                        class="controls text-sky-200"
                        role="group"
                        :aria-label="option.label"
                    >
                        <button
                            :aria-label="'Decrease ' + option.label"
                            :disabled="magnifier[key] <= option.min"
                            @click="adjustLens(key, -1)"
                        >
                            <MinusIcon />
                        </button>
                        <output class="text-center text-xs tabular-nums" :class="key === 'size' ? 'w-20' : 'w-16'">
                            {{ option.caption }} {{ magnifier[key] }}{{ option.unit }}
                        </output>
                        <button
                            :aria-label="'Increase ' + option.label"
                            :disabled="magnifier[key] >= option.max"
                            @click="adjustLens(key, 1)"
                        >
                            <PlusIcon />
                        </button>
                    </div>
                </template>
                <div class="controls">
                    <button :aria-label="$t('Zoom out')" :disabled="zoom === 1" @click="zoomAt(zoom / 1.5)">
                        <MinusIcon />
                    </button>
                    <button
                        class="w-14 text-xs tabular-nums"
                        :aria-label="$t('Fit photo')"
                        :title="$t('Fit photo (Escape)')"
                        :disabled="zoom === 1"
                        @click="resetZoom"
                    >
                        {{ zoom === 1 ? $t('Fit') : Math.round(zoom * 100) + '%' }}
                    </button>
                    <button :aria-label="$t('Zoom in')" :disabled="!ready || zoom >= 6" @click="zoomAt(zoom * 1.5)">
                        <PlusIcon />
                    </button>
                </div>
                <button
                    class="size-7 bg-white/5 leading-none aria-pressed:bg-sky-800 aria-pressed:ring-1 aria-pressed:ring-sky-300"
                    :title="$t('Toggle magnifier (M)')"
                    :aria-label="$t('Magnifier')"
                    aria-keyshortcuts="M"
                    :aria-pressed="magnifier.enabled"
                    :disabled="error"
                    @click="toggleMagnifier"
                >
                    🧭
                </button>
                <button
                    v-if="showShortcuts"
                    :aria-label="$t('Keyboard shortcuts')"
                    aria-haspopup="dialog"
                    aria-keyshortcuts="?"
                    :title="$t('Keyboard shortcuts (?)')"
                    class="size-7 bg-white/5 font-semibold leading-none"
                    @click="$emit('shortcuts')"
                >
                    ?
                </button>
            </div>
        </div>
        <div
            ref="viewport"
            class="photo-viewport relative min-h-0 flex-1 overflow-hidden select-none touch-none"
            :class="cursor"
            @wheel="wheel"
            @pointerdown="startDrag"
            @pointerenter="trackPointer"
            @pointermove="trackPointer"
            @pointerup="endDrag"
            @pointerleave="clearPointer"
            @pointercancel="clearPointer"
        >
            <p v-if="!ready" role="status" class="absolute inset-0 grid place-items-center text-slate-400">
                <span v-if="error" class="flex flex-wrap gap-3 justify-center items-center">
                    {{ $t('Photo unavailable') }}
                    <button v-if="photo.filename" class="underline" @click="retry">{{ $t('Retry') }}</button>
                    <button v-if="canSkip" class="underline" @click="$emit('skip')">{{ $t('Skip') }}</button>
                </span>
                <span v-else>{{ $t('Loading photo…') }}</span>
            </p>
            <img
                v-if="photo.filename"
                :key="attempt"
                ref="image"
                :src="resolvePhotoUrl(photo.filename)"
                :alt="`Photo #${photo.id}`"
                class="absolute inset-0 m-auto max-w-full max-h-full object-contain"
                draggable="false"
                :style="{
                    transform: `translate(${x}px, ${y}px) scale(${zoom})`,
                    visibility: ready ? 'visible' : 'hidden',
                }"
                @load="
                    error = false;
                    ready = true;
                "
                @error="
                    ready = false;
                    error = true;
                "
            />
            <canvas
                v-if="magnifier.enabled && ready"
                v-show="lensVisible"
                ref="lens"
                aria-hidden="true"
                class="pointer-events-none absolute left-0 top-0 rounded-full bg-[#0b111c] ring-2 ring-white shadow-xl shadow-black/75"
                :style="{ width: magnifier.size + 'px', height: magnifier.size + 'px' }"
            />
        </div>
    </section>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { ArrowTopRightOnSquareIcon, MapPinIcon, MinusIcon, PlusIcon } from '@heroicons/vue/24/outline';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { photoMapUrl } from '@/views/Maps/helpers/mapCoordinates';

const props = defineProps({
    photo: { type: Object, required: true },
    showMap: Boolean,
    showShortcuts: Boolean,
    canSkip: Boolean,
});
defineEmits(['shortcuts', 'skip']);
const attempt = ref(0);
function retry() {
    error.value = false;
    attempt.value++;
}
const magnifier = defineModel('magnifier', { type: Object, required: true });
const url = computed(() => props.showMap && photoMapUrl(props.photo));
const viewport = ref(null);
const image = ref(null);
const ready = ref(false);
const error = ref(!props.photo.filename);
watch(
    () => props.photo.filename,
    (filename) => {
        ready.value = false;
        error.value = !filename;
        attempt.value++;
        clearPointer();
        zoom.value = 1;
        x.value = y.value = 0;
    }
);
const zoom = ref(1);
const x = ref(0);
const y = ref(0);
const drag = ref(null);

const lens = ref(null);
const lensVisible = ref(false);
const lensControls = {
    size: { label: 'lens size', caption: 'Size', unit: 'px', min: 100, max: 320, step: 20 },
    zoom: { label: 'lens zoom', caption: 'Zoom', unit: '×', min: 1.5, max: 6, step: 0.5 },
};
const cursor = computed(() => {
    if (magnifier.value.enabled) return lensVisible.value ? 'cursor-none' : 'cursor-default';
    return zoom.value === 1 ? 'cursor-zoom-in' : drag.value ? 'cursor-grabbing' : 'cursor-grab';
});

function toggleMagnifier() {
    if (error.value) return;
    drag.value = null;
    magnifier.value = { ...magnifier.value, enabled: !magnifier.value.enabled };
}

function adjustLens(key, direction) {
    const { min, max, step } = lensControls[key];
    const current = magnifier.value[key];
    const next = Math.max(min, Math.min(max, current + direction * step));
    if (next !== current) magnifier.value = { ...magnifier.value, [key]: next };
}

// Sample original pixels under the pointer, including after the main image has been panned or zoomed.
let pointer = null;
function drawLens() {
    const canvas = lens.value;
    if (!canvas || !pointer) {
        lensVisible.value = false;
        return;
    }
    const photo = image.value;
    const rect = photo.getBoundingClientRect();
    const px = pointer.x - rect.left;
    const py = pointer.y - rect.top;
    if (px < 0 || py < 0 || px >= rect.width || py >= rect.height) {
        lensVisible.value = false;
        return;
    }

    const { size, zoom: power } = magnifier.value;
    const resolution = Math.round(size * window.devicePixelRatio);
    if (canvas.width !== resolution || canvas.height !== resolution) canvas.width = canvas.height = resolution;
    const area = viewport.value.getBoundingClientRect();
    const left = pointer.x - area.left - size / 2;
    const top = pointer.y - area.top - size / 2;
    canvas.style.transform = 'translate(' + left + 'px, ' + top + 'px)';
    const scaleX = photo.naturalWidth / rect.width;
    const scaleY = photo.naturalHeight / rect.height;
    const span = size / power;
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, resolution, resolution);
    ctx.drawImage(
        photo,
        (px - span / 2) * scaleX,
        (py - span / 2) * scaleY,
        span * scaleX,
        span * scaleY,
        0,
        0,
        resolution,
        resolution
    );
    lensVisible.value = true;
}

function trackPointer(event) {
    pointer = { x: event.clientX, y: event.clientY };
    if (drag.value) pan(event);
    if (magnifier.value.enabled) drawLens();
}

function clearPointer() {
    pointer = null;
    lensVisible.value = false;
    drag.value = null;
}

watch([lens, magnifier, zoom, x, y], drawLens, { flush: 'post' });
onMounted(() => window.addEventListener('resize', drawLens));
onUnmounted(() => window.removeEventListener('resize', drawLens));

function reposition(dx, dy) {
    const { clientWidth: width, clientHeight: height } = viewport.value;
    const { naturalWidth, naturalHeight } = image.value;
    const fit = Math.min(1, width / naturalWidth, height / naturalHeight);
    const bound = (offset, overflow) => {
        const limit = Math.max(0, overflow / 2);
        return Math.max(-limit, Math.min(offset, limit));
    };
    x.value = bound(dx, naturalWidth * fit * zoom.value - width);
    y.value = bound(dy, naturalHeight * fit * zoom.value - height);
}

function zoomAt(requested, pointer) {
    if (!ready.value) return;
    const box = viewport.value.getBoundingClientRect();
    const cx = pointer ? pointer.clientX - box.left - box.width / 2 : 0;
    const cy = pointer ? pointer.clientY - box.top - box.height / 2 : 0;
    const next = Math.max(1, Math.min(requested, 6));
    const ratio = next / zoom.value;
    zoom.value = next;
    reposition(cx + (x.value - cx) * ratio, cy + (y.value - cy) * ratio);
}

function wheel(event) {
    if (event.ctrlKey || event.metaKey || !ready.value) return;
    // Some browsers report Shift + wheel as horizontal scrolling.
    const delta = event.deltaY || (magnifier.value.enabled && event.shiftKey ? event.deltaX : 0);
    if (!delta) return;
    event.preventDefault();
    if (magnifier.value.enabled) {
        adjustLens(event.shiftKey ? 'size' : 'zoom', -Math.sign(delta));
        return;
    }
    zoomAt(zoom.value * (delta < 0 ? 1.2 : 1 / 1.2), event);
}

function startDrag(event) {
    if (event.button !== 0 || !ready.value) return;
    if (magnifier.value.enabled) {
        trackPointer(event);
        return;
    }
    viewport.value.setPointerCapture(event.pointerId);
    drag.value = { left: event.clientX, top: event.clientY, x: x.value, y: y.value, moved: false };
}

function pan(event) {
    if (!drag.value) return;
    const dx = event.clientX - drag.value.left;
    const dy = event.clientY - drag.value.top;
    if (Math.hypot(dx, dy) > 4) drag.value.moved = true;
    if (drag.value.moved) reposition(drag.value.x + dx, drag.value.y + dy);
}

function endDrag(event) {
    if (drag.value && !drag.value.moved) zoomAt(zoom.value === 1 ? 2 : 1, event);
    drag.value = null;
    if (event.pointerType === 'touch') clearPointer();
}

function resetZoom() {
    if (zoom.value === 1) return false;
    zoomAt(1);
    return true;
}
defineExpose({ ready, resetZoom, toggleMagnifier });
</script>

<style scoped>
.photo-viewport {
    margin: clamp(8px, 2dvh, 20px) clamp(12px, 2vw, 32px) clamp(18px, 4dvh, 40px);
}
.viewer-tools {
    @apply ml-auto flex flex-wrap items-center justify-end gap-2 text-slate-200;
}
.controls {
    @apply flex items-center rounded-lg bg-white/5;
}
button {
    @apply p-1.5 rounded-lg enabled:hover:bg-white/10 disabled:opacity-50;
}
button svg {
    @apply size-4;
}
</style>
