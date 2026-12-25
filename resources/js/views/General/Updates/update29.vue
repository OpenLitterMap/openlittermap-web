<template>
    <div class="update-content">
        <p>Hi everyone,</p>

        <p>
            It's been six months since my last email. Most of that time went into the global map, the tagging pages and
            the tools we use to review photos. I'm also about to start on something I've wanted to build for years:
            OpenLitterAI. More on that further down.
        </p>

        <p>Since then, 303 of you have uploaded 19,464 photos and added 35,654 tags across 31 countries. Thank you.</p>

        <h3>Global Map Improvements</h3>

        <p>You can now look at OpenLitterMap one year at a time, or all years together.</p>

        <p>
            Zoom into your town or your country and the map tells you how many photos are in view, how many different
            brands were recorded, and how many people and teams contributed. There's also a chart of global uploads for
            each year, and you can share a link to whatever year and place you're looking at.
        </p>

        <p>
            Public photos that haven't been verified yet now show up as amber points. Their images and tags stay hidden
            until they've been checked.
        </p>

        <p class="cta">
            <router-link to="/global" class="cta-button">Explore the global map</router-link>
        </p>

        <h3>Tagging</h3>

        <p>On the website you can now:</p>

        <ul class="bullets">
            <li>See how much XP a photo will earn before you save your tags.</li>
            <li>Move between photos without losing your edits.</li>
            <li>Come back to the same page and filters in My uploads.</li>
            <li>Zoom in on a photo to pick out smaller items.</li>
            <li>See which photos are verified and how many you have left to tag.</li>
            <li>
                Upload iPhone .HEIC photos on the <router-link to="/upload">upload page</router-link>, with their GPS
                location intact.
            </li>
        </ul>

        <p>
            <strong>Fixing older tags.</strong> In March I moved 521,000 photos to the new tagging system. Some of the
            older tags ended up duplicated or in the wrong category. I've been going through them and building tools to
            correct them properly, along with the counts and XP that depend on them. That work isn't finished. If
            something looks wrong on your own photos, email
            <a href="mailto:info@openlittermap.com">info@openlittermap.com</a> and tell me.
        </p>

        <h3>Schools and LitterWeek</h3>

        <p>
            Photos uploaded to a school team stay private until they've been tagged and a teacher has approved them.
            Teachers can correct the tags first, and a school can keep student names off the public map.
        </p>

        <p>
            I've also rebuilt the tools our reviewers use to verify photos. It's now easier to work through the oldest
            uploads, filter by country or contributor, and approve several at once. Teams and teachers will get the same
            tools soon.
        </p>

        <div class="invite">
            <p class="invite-title">LitterWeek: call for pilots in 2027</p>
            <p>
                <a href="https://litterweek.org" target="_blank">LitterWeek</a> is our five-day digital skills programme
                for schools. Students learn about citizen science and data, then go out and map the litter around them.
            </p>
            <p>
                I'm looking for schools, councils and community groups to run one in 2027. If that's you, or someone you
                know, email <a href="mailto:info@openlittermap.com">info@openlittermap.com</a> and tell me where you're
                based.
            </p>
            <p class="cta">
                <a href="https://litterweek.org" target="_blank" class="cta-button">Visit litterweek.org</a>
            </p>
        </div>

        <h3>A few other things</h3>

        <ul class="bullets">
            <li>
                I put together a <router-link to="/timeline">timeline of OpenLitterMap</router-link>, going back to 2008
                when I started mapping litter as a student at UCC.
            </li>
            <li>
                We're on Bluesky:
                <a href="https://bsky.app/profile/openlittermap.bsky.social" target="_blank"
                    >@openlittermap.bsky.social</a
                >
                for news and
                <a href="https://bsky.app/profile/olmbot.bsky.social" target="_blank">@olmbot.bsky.social</a> for daily
                stats.
            </li>
            <li>Someone was creating fake accounts in bulk, so sign-up now has a reCAPTCHA check.</li>
            <li>The platform now runs on PHP 8.5 and Laravel 13. It was on Laravel 11.</li>
        </ul>

        <h3>Ireland's EU Presidency</h3>

        <p>
            On 1st July 2026, the first day of Ireland's EU Presidency, we began a Parliamentary Question campaign to
            create a citizen audit of the national litter monitoring scam and to investigate the lack of pathways for
            postgraduate research. You can read the
            <a href="https://www.oireachtas.ie/en/debates/question/2026-07-01/96/" target="_blank"
                >first question and reply</a
            >
            on the Oireachtas website.
        </p>

        <p>
            You can find more in <a href="https://litterweek.org/tdg" target="_blank">The Democracy Gap</a>, the policy
            dossier I submitted to UNESCO and OECD headquarters in Paris on 1st January 2026.
        </p>

        <h3>OpenLitterAI</h3>

        <p>The slowest part of OpenLitterMap is tagging, especially if you come home with a few hundred photos.</p>

        <p>
            In 2027 I'm starting work on <strong>OpenLitterAI</strong>, open-source image recognition that suggests tags
            for your photos. You upload a photo, check what the model found, fix anything it got wrong and save.
        </p>

        <p>
            Between us we've tagged more than half a million photos by hand. That is what makes this possible, and it's
            why I spent so much of this year getting the tags right.
        </p>

        <p>I'll write more once it's under way.</p>

        <h3>Here's to 2027</h3>

        <p>OpenLitterMap turns 10 in April.</p>

        <p>
            In 2008 I was walking around Cork with a handheld GPS and a digital camera. Today people in more than 110
            countries have added over half a million photos.
        </p>

        <p>Thank you for being part of it. Happy new year.</p>

        <p>Seán</p>

        <p class="app-links">
            Don't have the app yet? Get OpenLitterMap on the
            <a href="https://apps.apple.com/ie/app/openlittermap/id1475982147" target="_blank">App Store</a> or
            <a href="https://play.google.com/store/apps/details?id=com.geotech.openlittermap" target="_blank"
                >Google Play</a
            >.
        </p>

        <p class="meta">
            Found a bug or have an idea? Email <a href="mailto:info@openlittermap.com">info@openlittermap.com</a>, or
            find me on <a href="https://github.com/OpenLitterMap/openlittermap-web" target="_blank">GitHub</a> and
            <a href="https://discord.gg/NAEUBwtAhT" target="_blank">Discord</a>.
        </p>
    </div>
</template>

<style scoped>
.update-content h3 {
    font-size: 1.35rem;
    color: #1a1a2e;
    margin: 2rem 0 1rem;
    padding-bottom: 0.5rem;
    border-bottom: 2px solid #2ecc71;
}

.update-content p {
    margin-bottom: 1rem;
    line-height: 1.6;
    color: #333;
}

.update-content .meta {
    font-size: 0.875rem;
    color: #888;
}

.update-content .bullets {
    list-style: disc;
    padding-left: 1.25rem;
    margin: 0 0 1rem;
}

.update-content .bullets li {
    padding: 0.25rem 0;
    line-height: 1.6;
    color: #333;
}

.update-content .bullets li::marker {
    color: #2ecc71;
}

.update-content .cta {
    text-align: center;
    margin: 1.5rem 0 0.5rem;
}

.update-content .cta-button {
    display: inline-block;
    padding: 0.875rem 1.875rem;
    background: #2ecc71;
    border-radius: 6px;
    color: #fff;
    font-weight: 700;
    text-decoration: none;
}

.update-content .invite {
    margin: 1.5rem 0 0.5rem;
    padding: 1.375rem 1.375rem 1rem;
    background: #effbf4;
    border-radius: 6px;
}

.update-content .invite-title {
    font-size: 1.25rem;
    font-weight: 700;
    color: #1a1a2e;
    margin-bottom: 0.625rem;
}

.update-content .app-links {
    text-align: center;
    font-size: 1.05rem;
    margin: 1.5rem 0;
}

.update-content a {
    color: #2ecc71;
}

.update-content a.cta-button {
    color: #fff;
}
</style>
