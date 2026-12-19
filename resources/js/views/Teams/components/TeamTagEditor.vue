<template>
    <div class="flex flex-col min-h-0 gap-3">
        <UnifiedTagSearch
            v-model="search"
            :autofocus="!compact"
            :tags="searchableTags"
            @tag-selected="drafts.handleTagSelection"
            @custom-tag="drafts.handleCustomTag"
            placeholder="Search tags to add..."
        />
        <ActiveTagsList
            class="min-h-0 flex-1"
            :compact="compact"
            :tags="activeTags"
            :brands="tagsStore.brands"
            :materials="tagsStore.materials"
            @update-quantity="drafts.updateTagQuantity"
            @set-picked-up="drafts.setPickedUp"
            @set-type="drafts.setTagType"
            @add-detail="drafts.addTagDetail"
            @remove-tag="drafts.removeTag"
            @remove-detail="drafts.removeTagDetail"
        />
    </div>
</template>

<script setup>
import { useTagsStore } from '@stores/tags/index.js';
import UnifiedTagSearch from '@/views/General/Tagging/v2/components/UnifiedTagSearch.vue';
import ActiveTagsList from '@/views/General/Tagging/v2/components/ActiveTagsList.vue';

const props = defineProps({
    drafts: { type: Object, required: true },
    compact: Boolean,
});
const search = defineModel({ type: String, default: '' });
const tagsStore = useTagsStore();
const { activeTags, searchableTags } = props.drafts;
</script>

<style scoped>
/* Give the name its own line in the 480px facilitator panel. */
:deep(.tag-controls) {
    flex-wrap: wrap;
    column-gap: 4px;
}
:deep(.tag-controls > button) {
    padding-inline: 6px;
}
:deep(.tag-controls .tag-name) {
    flex-basis: 100%;
}
</style>
