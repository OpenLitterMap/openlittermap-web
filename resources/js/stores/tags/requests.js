export const requests = {
    /**
     * Get all pre-defined tags for tagging
     */
    async GET_TAGS() {
        await axios
            .get('/api/tags')
            .then((response) => {
                console.log('GET_TAGS', response);

                this.initTags(response.data.tags);
            })
            .catch((error) => {
                console.error('GET_TAGS', error);
            });
    },

    async GET_ALL_TAGS() {
        try {
            const { data } = await axios.get('/api/tags/all');
            const fields = [
                'categories',
                'objects',
                'materials',
                'brands',
                'types',
                'category_objects',
                'category_object_types',
            ];
            if (!fields.every((field) => Array.isArray(data?.[field])) || !data.objects.length) {
                throw new Error('Invalid tag catalogue');
            }
            this.initAllTags(data);
            return true;
        } catch (error) {
            console.error('GET_ALL_TAGS', error);
            return false;
        }
    },
};
