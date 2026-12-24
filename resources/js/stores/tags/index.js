import { byId, indexTypes } from '@/composables/tagging/catalogue';
import { defineStore } from 'pinia';
import { requests } from './requests.js';
import { mutations } from './mutations.js';

export const catalogueRevisionKey = 'olm:tag-catalogue-revision';

export const useTagsStore = defineStore('tags', {
    state: () => ({
        // All Tags in their nested format
        // Category -> Object -> Materials
        groupedTags: [],

        // Non-tested tags in their native format
        categories: [],
        objects: [],
        materials: [],
        brands: [],
        types: [],
        categoryObjects: [],
        categoryObjectTypes: [],
    }),

    getters: {
        cloByCategoryAndObject: (state) =>
            new Map(state.categoryObjects.map((row) => [row.category_id + '/' + row.litter_object_id, row.id])),
        getCloId() {
            const index = this.cloByCategoryAndObject;
            return (categoryId, objectId) => index.get(categoryId + '/' + objectId) ?? null;
        },
        typesById: (state) => byId(state.types),
        typesByCloId() {
            return indexTypes(this.categoryObjectTypes, this.typesById);
        },
        getTypesForClo() {
            const index = this.typesByCloId;
            return (cloId) => index.get(cloId) ?? [];
        },
        objectsById: (state) => byId(state.objects),
        materialsByKey: (state) => new Map(state.materials.map((m) => [m.key, m])),
    },

    actions: {
        ...requests,
        ...mutations,
        refreshIfLoaded() {
            if (this.objects.length) return this.GET_ALL_TAGS();
        },
    },
});
