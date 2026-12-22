import i18n from '@/i18n.js';
import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';

const toast = useToast();
const t = i18n.global.t;

async function mutatePhotos(store, teamId, send, failure) {
    if (teamId !== store.teamId || store.submitting) return null;
    const version = store.teamVersion;
    store.submitting = true;
    try {
        const { data } = await send();
        if (version !== store.teamVersion || !data.success) return null;
        store.memberStats = [];
        await store.refresh(teamId, { afterWrite: true });
        return version === store.teamVersion ? data : null;
    } catch (error) {
        if (version !== store.teamVersion) return null;
        if (error.response?.status === 409) await store.refresh(teamId);
        if (version === store.teamVersion) toast.error(error.response?.data?.message || failure);
        return null;
    } finally {
        if (version === store.teamVersion) store.submitting = false;
    }
}

export const useTeamPhotosStore = defineStore('teamPhotos', {
    state: () => ({
        photos: {
            data: [],
            current_page: 1,
            last_page: 1,
            total: 0,
        },
        stats: {
            total: 0,
            pending: 0,
            approved: 0,
        },
        mapPoints: [],
        memberStats: [],
        filter: 'all', // 'all' | 'pending' | 'approved'
        loading: false,
        refreshing: false,
        photosRequest: 0,
        teamId: null,
        teamVersion: 0,
        canManageSchool: false,
        requestedPage: 1,
        draftFocus: null,
        appliedParams: {},
        photosError: false,
        submitting: false,
    }),

    getters: {
        pendingCount: (state) => state.stats.pending,
    },

    actions: {
        /**
         * Fetch paginated photos for a team.
         */
        async fetchPhotos(teamId, page = 1, extraParams = {}, options = {}) {
            const { preserveSelection = false, background = false } = options;
            if (teamId !== this.teamId) {
                const version = this.teamVersion + 1;
                const status = this.teamId === null ? this.filter : 'all';
                this.$reset();
                this.teamVersion = version;
                this.teamId = teamId;
                this.filter = status;
            }
            const request = ++this.photosRequest;
            const version = this.teamVersion;
            this.requestedPage = page;
            this.appliedParams = extraParams;
            this.photosError = false;
            // A live update can reuse the visible page, but must never expose an old page during navigation.
            this.refreshing = background && (!this.loading || this.refreshing) && this.photos.data.length > 0;
            this.loading = true;

            try {
                // Clean null/undefined values from extra params
                const cleanParams = Object.fromEntries(Object.entries(extraParams).filter(([, v]) => v != null));

                const { data } = await axios.get('/api/teams/photos', {
                    params: {
                        team_id: teamId,
                        status: this.filter,
                        page,
                        ...cleanParams,
                        ...(this.draftFocus ? { id: this.draftFocus.id } : {}),
                    },
                });

                if (version !== this.teamVersion || this.photosRequest !== request) return false;
                if (!data.success) throw new Error('Invalid team photo response');
                if (page > data.photos.last_page && data.photos.last_page > 0) {
                    return this.fetchPhotos(teamId, data.photos.last_page, extraParams, options);
                }
                this.canManageSchool = data.can_manage_school === true;
                this.photos = { ...data.photos, preserveSelection };
                this.stats = data.stats;
                return true;
            } catch (e) {
                if (version !== this.teamVersion || this.photosRequest !== request) return false;
                this.photos = { data: [], current_page: page, last_page: 1, total: 0, preserveSelection };
                if ([401, 403].includes(e.response?.status)) this.canManageSchool = false;
                this.photosError = true;
                console.error('fetchPhotos', e);
                return false;
            } finally {
                if (version === this.teamVersion && this.photosRequest === request) {
                    this.loading = false;
                    this.refreshing = false;
                }
            }
        },

        /**
         * Reload the current page with its filters. A response for a team the reviewer has left is ignored.
         */
        async refresh(teamId, { afterWrite = false } = {}) {
            if (teamId !== this.teamId) return false;
            if (afterWrite && this.draftFocus) {
                this.requestedPage = this.draftFocus.page;
                this.draftFocus = null;
            }
            return this.fetchPhotos(teamId, this.requestedPage, this.appliedParams, {
                preserveSelection: !afterWrite,
                background: !afterWrite && !this.submitting,
            });
        },

        // Both editors save the exact revision they opened. Only the queue follows with approval.
        async updateTags(photoId, tags, revision) {
            const version = this.teamVersion;
            if (!revision) throw new Error(t('Refresh the photo before saving.'));
            const { data } = await axios.patch(`/api/teams/photos/${photoId}/tags`, { tags, revision });
            if (!data.success) throw new Error(t('Failed to save edits'));
            if (version === this.teamVersion) this.memberStats = [];
            return data.photo;
        },

        /**
         * Update tags then approve in sequence (save edits flow).
         */
        async updateTagsAndApprove(teamId, photoId, tags, revision, published = false) {
            if (teamId !== this.teamId || this.submitting) return false;
            const version = this.teamVersion;
            this.submitting = true;
            let saved = false;
            let approved = false;
            try {
                const photo = await this.updateTags(photoId, tags, revision);
                if (version !== this.teamVersion) return false;
                saved = true;

                if (published) {
                    toast.success(t('Tags updated'));
                    await this.refresh(teamId, { afterWrite: true });
                    return version === this.teamVersion && { approved: false };
                }
                const { data: approval } = await axios.post('/api/teams/photos/approve', {
                    team_id: teamId,
                    photo_ids: [photoId],
                    revision: photo.revision,
                });
                if (version !== this.teamVersion) return false;
                approved = approval.approved_count === 1;
                if (approved) {
                    toast.success(t('Tags updated and photo approved'));
                } else {
                    toast.warning(t('Tags saved. No new approval was recorded.'));
                }
            } catch (e) {
                if (version !== this.teamVersion) return false;
                if (saved) toast.warning(t('Tags saved. Approval could not be confirmed.'));
                else toast.error(e.response?.data?.message || t('Failed to save edits'));
                if (!saved && e.response?.status !== 409) return false;
            } finally {
                if (version === this.teamVersion) this.submitting = false;
            }
            await this.refresh(teamId, { afterWrite: saved });
            return version === this.teamVersion && saved && { approved };
        },

        async approvePhotos(teamId, photoIds, revision) {
            const data = await mutatePhotos(
                this,
                teamId,
                () =>
                    axios.post('/api/teams/photos/approve', {
                        team_id: teamId,
                        photo_ids: photoIds,
                        revision,
                    }),
                t('Failed to approve photos')
            );
            return data?.approved_count ?? 0;
        },

        /**
         * Fetch map points for team.
         */
        async fetchMapPoints(teamId) {
            const version = this.teamVersion;
            try {
                const { data } = await axios.get('/api/teams/photos/map', {
                    params: { team_id: teamId },
                });

                if (version !== this.teamVersion || teamId !== this.teamId) return false;
                if (data.success) {
                    this.mapPoints = data.points;
                }
            } catch (e) {
                console.error('fetchMapPoints', e);
            }
        },

        /**
         * Delete a team photo (teacher only).
         */
        async deletePhoto(teamId, photoId, revision) {
            const data = await mutatePhotos(
                this,
                teamId,
                () =>
                    axios.delete(`/api/teams/photos/${photoId}`, {
                        params: { team_id: teamId, revision },
                    }),
                t('Failed to delete photo')
            );
            return !!data;
        },

        async revokePhotos(teamId, photoIds, revision) {
            const data = await mutatePhotos(
                this,
                teamId,
                () =>
                    axios.post('/api/teams/photos/revoke', {
                        team_id: teamId,
                        photo_ids: photoIds,
                        revision,
                    }),
                t('Failed to revoke photos')
            );
            return data?.revoked_count ?? 0;
        },

        /**
         * Fetch per-member stats for the team.
         */
        async fetchMemberStats(teamId) {
            const version = this.teamVersion;
            try {
                const { data } = await axios.get('/api/teams/photos/member-stats', {
                    params: { team_id: teamId },
                });

                if (version !== this.teamVersion || teamId !== this.teamId) return false;
                if (data.success) {
                    this.memberStats = data.members;
                }
            } catch (e) {
                console.error('fetchMemberStats', e);
            }
        },

        setFilter(filter) {
            this.filter = filter;
        },
    },
});
