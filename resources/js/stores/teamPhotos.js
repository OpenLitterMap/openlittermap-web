import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';

const toast = useToast();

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
        currentPhoto: null,
        mapPoints: [],
        memberStats: [],
        filter: 'all', // 'all' | 'pending' | 'approved'
        loading: false,
        photosRequest: 0,
        appliedParams: {},
        photosError: false,
        submitting: false,
        approving: false,
        errors: {},
    }),

    getters: {
        pendingCount: (state) => state.stats.pending,
        hasPending: (state) => state.stats.pending > 0,
    },

    actions: {
        /**
         * Fetch paginated photos for a team.
         */
        async fetchPhotos(teamId, page = 1, extraParams = {}) {
            const request = ++this.photosRequest;
            this.appliedParams = extraParams;
            this.photosError = false;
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
                    },
                });

                if (this.photosRequest !== request) return false;
                if (!data.success) throw new Error('Invalid team photo response');
                if (page > data.photos.last_page && data.photos.last_page > 0) {
                    return this.fetchPhotos(teamId, data.photos.last_page, extraParams);
                }
                this.photos = data.photos;
                this.stats = data.stats;
                return true;
            } catch (e) {
                if (this.photosRequest !== request) return false;
                this.photos = { data: [], current_page: 1, last_page: 1, total: 0 };
                this.photosError = true;
                console.error('fetchPhotos', e);
                return false;
            } finally {
                if (this.photosRequest === request) this.loading = false;
            }
        },

        /**
         * Fetch a single photo with tags for editing.
         */
        async fetchPhoto(photoId) {
            try {
                const { data } = await axios.get(`/api/teams/photos/${photoId}`);

                if (data.success) {
                    this.currentPhoto = data.photo;
                }
            } catch (e) {
                console.error('fetchPhoto', e);
            }
        },

        /**
         * Update tags on a photo (teacher edit, CLO format).
         */
        async updateTags(photoId, tags) {
            this.errors = {};
            this.submitting = true;

            try {
                const { data } = await axios.patch(`/api/teams/photos/${photoId}/tags`, {
                    tags,
                });

                if (data.success) {
                    this.currentPhoto = data.photo;

                    // Update in list
                    const idx = this.photos.data.findIndex((p) => p.id === photoId);
                    if (idx !== -1) {
                        this.photos.data[idx] = data.photo;
                    }

                    return true;
                }

                return false;
            } catch (e) {
                if (e?.response?.status === 422) {
                    this.errors = e.response.data.errors || {};
                }
                toast.error('Failed to update tags');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        /**
         * Update tags then approve in sequence (save edits flow).
         */
        async updateTagsAndApprove(teamId, photoId, tags, revision) {
            this.submitting = true;
            let saved = false;
            try {
                const { data } = await axios.patch(`/api/teams/photos/${photoId}/tags`, { tags, revision });
                if (!data.success) throw new Error('Failed to save edits');
                saved = true;

                const { data: approval } = await axios.post('/api/teams/photos/approve', {
                    team_id: teamId,
                    photo_ids: [photoId],
                    revision: data.photo.revision,
                });
                if (approval.approved_count === 1) {
                    this.memberStats = [];
                    toast.success('Tags updated and photo approved');
                } else {
                    toast.warning('Tags saved. No new approval was recorded.');
                }
            } catch (e) {
                if (saved) toast.warning('Tags saved. Approval could not be confirmed.');
                else toast.error(e.response?.data?.message || 'Failed to save edits');
                if (!saved && e.response?.status !== 409) return false;
            } finally {
                this.submitting = false;
            }
            await this.fetchPhotos(teamId, this.photos.current_page, this.appliedParams);
            return saved;
        },

        /**
         * Approve specific photos or all pending.
         */
        async approvePhotos(teamId, photoIds = null, revision) {
            this.approving = true;
            this.submitting = true;

            try {
                const payload = { team_id: teamId, revision };

                if (photoIds) {
                    payload.photo_ids = photoIds;
                } else {
                    payload.approve_all = true;
                }

                const { data } = await axios.post('/api/teams/photos/approve', payload);

                if (data.success) {
                    this.memberStats = [];
                    await this.fetchPhotos(teamId, this.photos.current_page, this.appliedParams);
                    return data.approved_count;
                }

                return 0;
            } catch (e) {
                console.error('approvePhotos', e);
                if (e.response?.status === 409)
                    await this.fetchPhotos(teamId, this.photos.current_page, this.appliedParams);
                toast.error(e.response?.data?.message || 'Failed to approve photos');
                return 0;
            } finally {
                this.approving = false;
                this.submitting = false;
            }
        },

        /**
         * Fetch map points for team.
         */
        async fetchMapPoints(teamId) {
            try {
                const { data } = await axios.get('/api/teams/photos/map', {
                    params: { team_id: teamId },
                });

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
        async deletePhoto(teamId, photoId) {
            this.submitting = true;

            try {
                const { data } = await axios.delete(`/api/teams/photos/${photoId}`, {
                    params: { team_id: teamId },
                });

                if (data.success) {
                    this.stats = data.stats;
                    this.memberStats = [];
                    await this.fetchPhotos(teamId, this.photos.current_page, this.appliedParams);
                    return true;
                }

                return false;
            } catch (e) {
                console.error('deletePhoto', e);
                toast.error('Failed to delete photo');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        /**
         * Revoke approval on photos (teacher only).
         */
        async revokePhotos(teamId, photoIds = null) {
            this.submitting = true;

            try {
                const payload = { team_id: teamId };

                if (photoIds) {
                    payload.photo_ids = photoIds;
                } else {
                    payload.revoke_all = true;
                }

                const { data } = await axios.post('/api/teams/photos/revoke', payload);

                if (data.success) {
                    this.memberStats = [];
                    await this.fetchPhotos(teamId, this.photos.current_page, this.appliedParams);
                    return data.revoked_count;
                }

                return 0;
            } catch (e) {
                console.error('revokePhotos', e);
                toast.error('Failed to revoke photos');
                return 0;
            } finally {
                this.submitting = false;
            }
        },

        /**
         * Fetch per-member stats for the team.
         */
        async fetchMemberStats(teamId) {
            try {
                const { data } = await axios.get('/api/teams/photos/member-stats', {
                    params: { team_id: teamId },
                });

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

        clearCurrentPhoto() {
            this.currentPhoto = null;
        },
    },
});
