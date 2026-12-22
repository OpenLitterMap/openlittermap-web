<template>
    <div data-tag-editor class="flex flex-col min-h-0" :class="{ 'gap-3': !compact, facilitator: !compact && !upload }">
        <UnifiedTagSearch
            :key="searchKey"
            :class="compact ? 'queue-search mx-3 shrink-0' : 'shrink-0'"
            :autofocus="false"
            :input-id="upload ? 'unified-tag-search-input' : 'queue-search'"
            :tags="searchableTags"
            @tag-selected="editor.handleTagSelection"
            @custom-tag="editor.handleCustomTag"
            :placeholder="upload ? $t('Search All Tags or Create Your Own!') : $t('Search tags to add…  ( / )')"
        />
        <slot />
        <ActiveTagsList
            :has-photos="hasPhotos"
            class="min-h-0 flex-1"
            :compact="compact"
            :upload="upload"
            :tags="activeTags"
            :brands="tagsStore.brands"
            :materials="tagsStore.materials"
            @update-quantity="editor.updateTagQuantity"
            @set-picked-up="editor.setPickedUp"
            @set-type="editor.setTagType"
            @add-detail="editor.addTagDetail"
            @remove-tag="editor.removeTag"
            @remove-detail="editor.removeTagDetail"
        />
    </div>
</template>

<script setup>
import { useTagsStore } from '@stores/tags/index.js';
import UnifiedTagSearch from './UnifiedTagSearch.vue';
import ActiveTagsList from './ActiveTagsList.vue';

const props = defineProps({
    editor: { type: Object, required: true },
    compact: Boolean,
    upload: Boolean,
    hasPhotos: { type: Boolean, default: true },
    searchKey: Number,
});

const tagsStore = useTagsStore();
const { activeTags, searchableTags } = props.editor;
</script>

<style scoped>
/* Give the name its own line in the 480px facilitator panel. */
.facilitator :deep(.tag-controls) {
    flex-wrap: wrap;
    column-gap: 4px;
}
.facilitator :deep(.tag-controls > button) {
    padding-inline: 6px;
}
.facilitator :deep(.tag-controls .tag-name) {
    flex-basis: 100%;
}
</style>
