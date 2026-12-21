<?php

namespace App\Services\Photos;

use App\Models\Photo;
use App\Services\Tags\ReviewTags;

final class UploadRevision
{
    // Queued XP bookkeeping touches updated_at independently of owner edits.
    public static function forPhoto(Photo $photo, array $tags): string
    {
        return hash('sha256', json_encode([
            $photo->id, $photo->user_id, $photo->team_id, $photo->filename,
            $photo->verified, $photo->is_public, $photo->team_approved_at, $photo->approved_at,
            $photo->summary, $tags,
        ], JSON_THROW_ON_ERROR));
    }

    /** Caller holds the photo lock. Older mobile clients omit the revision. */
    public static function check(Photo $photo, ?string $revision): void
    {
        if ($revision === null) {
            return;
        }

        $photo->load(ReviewTags::UPLOAD_RELATIONS);
        $current = self::forPhoto($photo, ReviewTags::forPhoto($photo, upload: true));
        $photo->unsetRelation('photoTags');
        abort_if($revision !== $current, 409, 'This photo has changed. Review the latest tags before continuing.');
    }
}
