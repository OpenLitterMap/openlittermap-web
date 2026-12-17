<template>
    <section class="min-w-0 min-h-0 flex flex-col bg-[#0b111c]" aria-label="Review photo">
        <div class="flex items-center justify-between gap-3 px-4 py-2 text-sm text-slate-400">
            <div class="flex items-center min-w-0 gap-3">
                <a
                    v-if="url"
                    :href="url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="`Open photo #${photo.id} on the map in a new tab`"
                    class="inline-flex items-center gap-1.5 font-semibold text-sky-300 hover:underline whitespace-nowrap"
                >
                    <MapPinIcon class="size-4" />Photo #{{ photo.id }}<ArrowTopRightOnSquareIcon class="size-4" />
                </a>
                <template v-else>
                    <span class="text-white whitespace-nowrap">Photo #{{ photo.id }}</span>
                    <span class="whitespace-nowrap">Location unavailable</span>
                </template>
                <span v-if="photo.country_relation" class="truncate border-l border-slate-700 pl-3">
                    {{ photo.country_relation.country }}
                </span>
            </div>
            <div class="flex items-center gap-1 rounded-lg bg-white/5 text-slate-200">
                <button aria-label="Zoom out" :disabled="zoom === 1" @click="zoomAt(zoom / 1.5)"><MinusIcon /></button>
                <button
                    class="w-14 text-xs tabular-nums"
                    aria-label="Fit photo"
                    title="Fit photo (Escape)"
                    :disabled="zoom === 1"
                    @click="resetZoom"
                >
                    {{ zoom === 1 ? 'Fit' : Math.round(zoom * 100) + '%' }}
                </button>
                <button aria-label="Zoom in" :disabled="!ready || zoom >= 6" @click="zoomAt(zoom * 1.5)">
                    <PlusIcon />
                </button>
            </div>
        </div>
        <div
            ref="viewport"
            class="photo-viewport relative min-h-0 flex-1 overflow-hidden select-none touch-none"
            :class="zoom === 1 ? 'cursor-zoom-in' : drag ? 'cursor-grabbing' : 'cursor-grab'"
            @wheel="wheel"
            @pointerdown="startDrag"
            @pointermove="pan"
            @pointerup="endDrag"
            @pointercancel="drag = null"
        >
            <p v-if="!ready" role="status" class="absolute inset-0 grid place-items-center text-slate-400">
                {{ error ? 'Photo unavailable' : 'Loading photo…' }}
            </p>
            <img
                v-if="photo.filename"
                ref="image"
                :src="resolvePhotoUrl(photo.filename)"
                :alt="`Photo #${photo.id}`"
                class="absolute inset-0 m-auto max-w-full max-h-full object-contain"
                draggable="false"
                :style="{
                    transform: `translate(${x}px, ${y}px) scale(${zoom})`,
                    visibility: ready ? 'visible' : 'hidden',
                }"
                @load="ready = true"
                @error="error = true"
            />
        </div>
    </section>
</template>

<script setup>
import { ref, computed } from 'vue';
import { ArrowTopRightOnSquareIcon, MapPinIcon, MinusIcon, PlusIcon } from '@heroicons/vue/24/outline';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { photoMapUrl } from '@/views/Maps/helpers/mapCoordinates';

const props = defineProps({ photo: { type: Object, required: true } });
const url = computed(() => photoMapUrl(props.photo));
const viewport = ref(null);
const image = ref(null);
const ready = ref(false);
const error = ref(!props.photo.filename);
const zoom = ref(1);
const x = ref(0);
const y = ref(0);
const drag = ref(null);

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
    event.preventDefault();
    zoomAt(zoom.value * (event.deltaY < 0 ? 1.2 : 1 / 1.2), event);
}

function startDrag(event) {
    if (event.button !== 0 || !ready.value) return;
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
}

function resetZoom() {
    if (zoom.value === 1) return false;
    zoomAt(1);
    return true;
}
defineExpose({ resetZoom });
</script>

<style scoped>
.photo-viewport {
    margin: clamp(8px, 2dvh, 20px) clamp(12px, 2vw, 32px) clamp(18px, 4dvh, 40px);
}
button {
    @apply p-1.5 rounded-lg enabled:hover:bg-white/10 disabled:opacity-50;
}
button svg {
    @apply size-4;
}
</style>
