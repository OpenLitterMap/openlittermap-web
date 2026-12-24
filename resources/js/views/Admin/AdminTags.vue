<template>
    <main class="tags-page min-h-screen bg-gradient-to-br from-slate-950 via-slate-900 to-teal-950 text-slate-100">
        <div class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-7">
            <header class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Tag management</h1>
                    <p class="mt-1 text-sm text-slate-400">Review missing catalogue links and object replacements.</p>
                </div>
                <div class="flex items-center gap-3">
                    <span
                        v-if="loaded"
                        class="text-xs font-medium"
                        :class="store.apply_enabled ? 'text-amber-300' : 'text-slate-300'"
                    >
                        {{ store.apply_enabled ? 'Local MySQL' : 'Preview only' }}
                    </span>
                    <button class="action" :disabled="busy" @click="refresh">Refresh</button>
                </div>
            </header>
            <p v-if="error && !dialog?.open" class="notice" role="alert">{{ error }}</p>
            <p v-if="!loaded && busy" role="status">Loading tag counts…</p>
            <template v-if="loaded">
                <dl
                    class="grid grid-cols-2 divide-x divide-white/10 rounded-xl border border-white/10 bg-white/[0.04] sm:grid-cols-4"
                >
                    <div v-for="(value, label) in totals" :key="label" class="px-4 py-3 sm:px-6">
                        <dt class="text-xs font-medium text-slate-300">{{ label }}</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">{{ number(value) }}</dd>
                    </div>
                </dl>
                <section
                    v-if="run"
                    class="space-y-2 rounded-xl border border-teal-300/30 bg-teal-300/5 p-4 text-sm"
                    aria-live="polite"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <b class="break-all">{{ sourceName(run) }} → {{ target(run) }}</b>
                        <span class="capitalize">{{ run.state }}</span>
                        <button v-if="!run.active" class="action" @click="run = null">Dismiss</button>
                    </div>
                    <template v-if="run.active">
                        <progress
                            class="w-full accent-teal-400"
                            :max="run.total_rows || 1"
                            :value="moved"
                            aria-label="Records migrated"
                        />
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span>{{ number(moved) }} of {{ number(run.total_rows) }} records migrated</span>
                            <button v-if="canRecover" class="action" :disabled="busy" @click="recover">
                                {{ run.state === 'queued' ? 'Cancel queued run' : 'Recover stalled run' }}
                            </button>
                        </div>
                        <p v-if="run.state === 'queued'" class="text-slate-300">
                            Waiting for the dedicated tag migration worker.
                        </p>
                    </template>
                    <p v-if="run.result">{{ completion(run.result) }}</p>
                    <p v-if="run.state === 'failed'" class="text-amber-200">Check the run report before retrying.</p>
                    <details v-if="run.output">
                        <summary>Technical log</summary>
                        <pre>{{ run.output }}</pre>
                    </details>
                </section>
                <nav aria-label="Tag management" class="flex flex-wrap gap-x-6 border-b border-white/10">
                    <button
                        v-for="label in tabs"
                        :key="label"
                        :aria-pressed="tab === label"
                        class="border-b-2 py-3 text-sm font-medium"
                        :class="
                            tab === label
                                ? 'border-teal-300 text-teal-200'
                                : 'border-transparent text-slate-400 hover:text-white'
                        "
                        @click="selectTab(label)"
                    >
                        {{ label }}
                    </button>
                </nav>
                <div class="flex flex-wrap items-center gap-3">
                    <input
                        v-model.trim="search"
                        type="search"
                        class="control min-w-0 flex-auto sm:max-w-sm"
                        placeholder="Search objects, categories or types…"
                        aria-label="Search tags"
                    />
                    <select v-if="tab !== tabs[2]" v-model="category" class="control" aria-label="Filter by category">
                        <option value="">All categories</option>
                        <option v-for="name in categories" :key="name">{{ name }}</option>
                    </select>
                    <select v-if="tab === tabs[0]" v-model="status" class="control" aria-label="Filter by status">
                        <option value="">All statuses</option>
                        <option v-for="key in statuses" :key="key" :value="key">{{ labels[key] }}</option>
                    </select>
                    <div class="flex items-center gap-2 sm:hidden">
                        <label class="text-xs text-slate-300">
                            Sort by
                            <select class="control ml-1" :value="sort.key" @change="sortColumn($event.target.value)">
                                <option v-for="column in columns" :key="column.key" :value="column.key">
                                    {{ column.label }}
                                </option>
                            </select>
                        </label>
                        <button
                            class="action"
                            :aria-label="sort.desc ? 'Sort ascending' : 'Sort descending'"
                            @click="sortColumn(sort.key)"
                        >
                            {{ sort.desc ? '↓' : '↑' }}
                        </button>
                    </div>
                    <span class="ml-auto text-xs text-slate-400" role="status">
                        {{ number(filtered.length) }} {{ filtered.length === 1 ? 'result' : 'results' }}
                    </span>
                </div>
                <div class="overflow-x-auto rounded-xl border border-white/10 bg-slate-900/60">
                    <table>
                        <thead>
                            <tr>
                                <th
                                    v-for="column in columns"
                                    :key="column.key"
                                    scope="col"
                                    :aria-sort="
                                        sort.key === column.key ? (sort.desc ? 'descending' : 'ascending') : undefined
                                    "
                                >
                                    <button
                                        type="button"
                                        class="flex w-full items-center gap-1 text-left hover:text-white focus-visible:text-teal-200"
                                        :class="{
                                            'text-teal-200': sort.key === column.key,
                                            'justify-end': column.key === 'broken',
                                        }"
                                        @click="sortColumn(column.key)"
                                    >
                                        {{ column.label }}
                                        <ArrowsUpDownIcon
                                            v-if="sort.key !== column.key"
                                            class="h-3.5 w-3.5 shrink-0 text-slate-500"
                                        />
                                        <ArrowDownIcon
                                            v-else
                                            class="h-3.5 w-3.5 shrink-0"
                                            :class="{ 'rotate-180': !sort.desc }"
                                        />
                                    </button>
                                </th>
                                <th v-if="tab === tabs[0]"><span class="sr-only">Action</span></th>
                                <th v-if="tab === tabs[2]">Report</th>
                            </tr>
                        </thead>
                        <tbody v-if="tab === tabs[0]">
                            <tr v-for="item in filtered" :key="item.id">
                                <td class="font-semibold text-white">{{ item.old }}</td>
                                <td data-label="Category">{{ categoryNames(item) }}</td>
                                <td data-label="Broken records" class="tabular-nums sm:text-right">
                                    {{ number(item.broken) }}
                                </td>
                                <td data-label="Recommended">{{ recommendation(item) || '—' }}</td>
                                <td data-label="Status">
                                    <span class="badge" :class="tone(item.status)">{{ labels[item.status] }}</span>
                                </td>
                                <td class="sm:text-right">
                                    <button class="action" :disabled="busy" @click="inspect(item)">
                                        {{
                                            item.source_category && !item.repair_link && item.status !== 'xp_review'
                                                ? 'Preview move'
                                                : isReady(item)
                                                  ? 'Preview'
                                                  : 'Inspect'
                                        }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                        <tbody v-else-if="tab === tabs[1]">
                            <tr v-for="item in filtered" :key="item.id">
                                <td class="font-semibold">{{ item.object }}</td>
                                <td data-label="Category">{{ item.category }}</td>
                                <td data-label="Types" class="max-w-md">
                                    <span
                                        v-for="type in item.types"
                                        :key="type"
                                        class="badge m-0.5 bg-teal-400/10 text-teal-200"
                                        >{{ type }}</span
                                    >{{ item.types.length ? '' : '—' }}
                                </td>
                                <td data-label="Records">{{ number(item.records) }}</td>
                                <td data-label="Items">{{ number(item.items) }}</td>
                            </tr>
                        </tbody>
                        <tbody v-else>
                            <tr v-for="item in filtered" :key="item.id || item.old">
                                <td class="font-semibold">{{ sourceName(item) }}</td>
                                <td data-label="Replacement">{{ target(item) }}</td>
                                <td data-label="Date">{{ new Date(item.date).toLocaleString() }}</td>
                                <td data-label="Operator">{{ item.admin_id ? '#' + item.admin_id : '—' }}</td>
                                <td data-label="State" class="capitalize">{{ item.state }}</td>
                                <td class="sm:text-right">
                                    <button v-if="item.id" class="action" :disabled="busy" @click="report(item.id)">
                                        View report</button
                                    ><span v-else>Recorded retirement</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="!filtered.length" class="p-8 text-center text-sm text-slate-300">No matching entries.</p>
                </div>
            </template>
        </div>

        <dialog
            ref="dialog"
            aria-labelledby="detail-title"
            class="m-auto max-h-[94dvh] w-[94vw] max-w-xl flex-col overflow-hidden rounded-2xl border border-white/15 bg-slate-900 p-0 text-sm text-slate-100 shadow-2xl backdrop:bg-black/70 open:flex"
            @close="detail = null"
        >
            <header class="flex shrink-0 items-center gap-3 px-4 pt-3 sm:px-5">
                <h2 id="detail-title" class="font-semibold text-slate-200">
                    {{
                        !detail
                            ? 'Migration report'
                            : isLinkOnly(row)
                              ? 'Repair link'
                              : row.source_category
                                ? 'Move tag'
                                : 'Replace tag'
                    }}
                </h2>
                <span
                    v-if="detail && !row.source_category && affectedCategories(row).length > 1"
                    class="badge bg-white/5 text-slate-300"
                >
                    {{ categoryNames(row) }}
                </span>
                <button
                    v-if="row?.source_category && !row.move_locked"
                    class="ml-auto py-2 text-xs font-medium text-teal-200 hover:underline disabled:opacity-50"
                    :disabled="busy || moveDirty"
                    :aria-expanded="editingMove"
                    aria-controls="move-destination"
                    @click="editingMove = !editingMove"
                >
                    {{ editingMove ? 'Hide options' : 'Change destination' }}
                </button>
                <button
                    class="-mr-1 shrink-0 rounded-lg p-2 text-slate-400 hover:bg-white/10 hover:text-white"
                    :class="{ 'ml-auto': !row?.source_category || row.move_locked }"
                    aria-label="Close"
                    @click="dialog.close()"
                >
                    <XMarkIcon class="h-5 w-5" />
                </button>
            </header>
            <div class="space-y-3 overflow-y-auto overscroll-contain px-4 pb-3 pt-1 sm:px-5" :key="row?.id">
                <div v-if="mapping && isLinkOnly(row ?? reportedRun)" aria-label="Tag change" role="group">
                    <p class="font-semibold text-teal-200">{{ mapping.from }}/{{ mapping.old }}</p>
                    <p v-if="detail" class="text-slate-300">
                        Restore the missing catalogue link. Keep the same object and category on every photo.
                    </p>
                </div>
                <div
                    v-else-if="mapping"
                    role="group"
                    aria-label="Tag change"
                    aria-live="polite"
                    class="grid grid-cols-[1fr_auto_1fr] items-stretch gap-2 sm:gap-3"
                >
                    <div class="rounded-lg border border-white/10 bg-white/5 p-2.5 sm:p-3">
                        <p class="mb-1 text-xs font-medium text-slate-300">Old tag</p>
                        <p class="text-sm font-semibold sm:text-base">
                            <span v-if="mapping.from" class="block font-normal text-slate-300 sm:inline"
                                >{{ mapping.from }}/</span
                            >{{ mapping.old }}
                        </p>
                    </div>
                    <span class="self-center text-2xl text-teal-300" aria-hidden="true">→</span>
                    <div class="rounded-lg border border-teal-300/30 bg-teal-400/10 p-2.5 sm:p-3">
                        <p class="mb-1 text-xs font-medium text-teal-300">New tag</p>
                        <p class="text-sm font-semibold text-teal-100 sm:text-base">
                            <span v-if="mapping.to" class="block font-normal text-teal-200 sm:inline"
                                >{{ mapping.to }}/</span
                            >{{ mapping.next }}
                        </p>
                        <p v-if="mapping.type" class="mt-1 text-xs text-teal-200">Type · {{ mapping.type }}</p>
                        <p v-if="row?.material" class="mt-1 text-xs text-teal-200">Material · {{ row.material }}</p>
                    </div>
                </div>
                <template v-if="detail">
                    <fieldset
                        v-if="row.source_category && !row.move_locked"
                        v-show="editingMove"
                        id="move-destination"
                        :disabled="busy"
                        class="space-y-2"
                    >
                        <legend :class="customMove ? 'text-xs text-slate-300' : 'sr-only'">
                            Recommended destination · {{ target(recommended) }}
                        </legend>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <label
                                >Category
                                <select class="control mt-1 w-full" v-model="choice.category" @change="changeCategory">
                                    <option v-for="name in moveCategories" :key="name" :value="name">{{ name }}</option>
                                </select>
                            </label>
                            <label
                                >Object
                                <select
                                    class="control mt-1 w-full"
                                    v-model="choice.object"
                                    @change="
                                        choice.type = null;
                                        invalidateMove();
                                    "
                                >
                                    <option value="" disabled>Choose object</option>
                                    <option v-for="link in moveLinks" :key="link.id" :value="link.object">
                                        {{ link.object }}
                                    </option>
                                </select>
                            </label>
                            <label class="col-span-2 sm:col-span-1"
                                >Type
                                <select
                                    class="control mt-1 w-full"
                                    v-model="choice.type"
                                    :disabled="!moveTypes.length"
                                    @change="invalidateMove"
                                >
                                    <option :value="null">No type</option>
                                    <option v-for="type in moveTypes" :key="type" :value="type">{{ type }}</option>
                                </select>
                            </label>
                        </div>
                        <div v-if="moveDirty || customMove" class="flex flex-wrap gap-2">
                            <button
                                v-if="moveDirty"
                                class="action primary"
                                :disabled="!choice.object"
                                @click="refreshPreview"
                            >
                                Preview selection
                            </button>
                            <button v-if="customMove" class="action" @click="resetMove">Use recommendation</button>
                        </div>
                    </fieldset>
                    <p v-if="!moveDirty && !detail.passed && row.reason" class="notice">{{ row.reason }}</p>
                    <dl class="grid grid-cols-3 gap-2 border-y border-white/10 py-2 tabular-nums">
                        <div v-for="(value, label) in impact" :key="label">
                            <dt class="text-xs text-slate-400">{{ label }}</dt>
                            <dd class="text-lg font-semibold">{{ number(value) }}</dd>
                        </div>
                    </dl>
                    <p v-if="row.excluded_records" class="text-slate-300">
                        {{ number(row.excluded_records) }}
                        {{ row.repair_link ? 'other records' : 'records in other categories' }} will stay unchanged.
                    </p>
                    <p v-if="row.prepare_type && detail.passed" class="text-sm text-teal-200">
                        Apply adds the {{ row.type }} type to
                        {{ row.destination_category || row.categories[0].category }}/{{ row.new }}. Existing
                        {{ row.new }} tags stay unchanged.
                    </p>
                    <details
                        v-if="
                            !row.repair_link &&
                            !moveDirty &&
                            (row.categories.length > 1 || row.prepare_links?.length || !detail.passed)
                        "
                        :open="!!row.prepare_links?.length || row.status === 'destination_missing'"
                    >
                        <summary class="text-xs font-medium">Records by category</summary>
                        <div
                            v-for="part in row.categories"
                            :key="part.category"
                            class="mt-2 grid grid-cols-[1fr_auto_1fr] items-center gap-2 text-xs sm:gap-3"
                        >
                            <div>
                                <p>{{ part.category || 'Unknown' }}/{{ row.old }}</p>
                                <p class="text-slate-400">{{ part.missing ? 'Old tag unlinked' : 'Old tag linked' }}</p>
                            </div>
                            <template v-if="row.new && row.status !== 'disputed'">
                                <span aria-hidden="true">→</span>
                                <div class="text-teal-200">
                                    <p>{{ row.destination_category || part.category }}/{{ row.new }}</p>
                                    <p>{{ linkStatus(row.destination_category || part.category) }}</p>
                                </div>
                            </template>
                            <p class="col-span-3 -mt-1 text-slate-300">
                                {{ number(part.records) }} records · {{ number(part.items) }} items
                            </p>
                        </div>
                        <p v-for="category in additionalLinks(row)" :key="category" class="mt-2 text-xs text-teal-200">
                            Apply also adds {{ category }}/{{ row.new }} for future tagging. No records move there.
                        </p>
                    </details>
                    <template v-if="row.repair_link && detail.passed">
                        <p v-if="row.old !== row.new" class="text-teal-200">
                            Only unlinked records move. {{ row.source_category }}/{{ row.old }} stays available for
                            future tagging.
                        </p>
                        <p v-for="category in additionalLinks(row)" :key="category" class="text-teal-200">
                            Apply also makes {{ category }}/{{ row.new }} available for future tagging. No records move
                            there.
                        </p>
                    </template>
                    <p
                        v-if="row.records > row.broken || row.quick_tags || (!moveDirty && row.xp_delta)"
                        class="text-amber-200"
                    >
                        <span v-if="row.records > row.broken">
                            Includes {{ number(row.records - row.broken) }} records with valid links.
                        </span>
                        <span v-if="row.quick_tags">{{ number(row.quick_tags) }} saved quick tags affected.</span>
                        <span v-if="!moveDirty && row.xp_delta">
                            {{ xpChange }} XP per item.
                            <template v-if="row.status === 'xp_review'">
                                {{ signed(row.xp_delta * row.items) }} object XP before whole-photo rescoring.
                            </template>
                        </span>
                    </p>
                    <p v-if="row.material && detail.impact" class="text-sm text-teal-200">
                        Add {{ row.material }} to {{ number(detail.impact.material_additions) }} records. Keep existing
                        materials.
                    </p>
                    <p v-if="detail.impact?.xp_changed && !moveDirty" class="text-xs text-amber-200">
                        Rebuilding summaries changes XP on {{ number(detail.impact.xp_changed) }}
                        {{ detail.impact.xp_changed === 1 ? 'photo' : 'photos' }}
                        ({{ signed(detail.impact.xp_delta) }} XP overall).
                    </p>
                    <section
                        v-if="example && !moveDirty"
                        aria-label="Photo preview"
                        :aria-busy="paging"
                        class="space-y-2 rounded-xl bg-white/5 p-3"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-1 text-xs text-slate-300">
                            <span class="font-medium">Verified photos</span>
                            <div v-if="pagination" class="flex items-center gap-2 tabular-nums">
                                <button
                                    v-if="pagination.last_page > 1"
                                    class="page-button"
                                    aria-label="Previous photos"
                                    :disabled="busy || pagination.page === 1"
                                    @click="loadPage(pagination.page - 1)"
                                >
                                    <ChevronLeftIcon class="h-4 w-4" />
                                </button>
                                <span aria-live="polite">{{ paging ? 'Loading…' : pageRange }}</span>
                                <button
                                    v-if="pagination.last_page > 1"
                                    class="page-button"
                                    aria-label="Next photos"
                                    :disabled="busy || pagination.page === pagination.last_page"
                                    @click="loadPage(pagination.page + 1)"
                                >
                                    <ChevronRightIcon class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                        <div class="grid grid-cols-5 gap-2">
                            <button
                                v-for="(sample, index) in detail.samples"
                                :key="sample.id"
                                class="aspect-square min-w-0 overflow-hidden rounded-lg bg-slate-800 hover:ring-2 hover:ring-teal-200 aria-pressed:ring-2 aria-pressed:ring-teal-300"
                                :aria-label="'Select photo ' + sample.id"
                                :aria-pressed="index === exampleIndex"
                                @click="exampleIndex = index"
                            >
                                <img
                                    class="h-full w-full object-cover text-xs"
                                    :src="resolvePhotoUrl(sample.filename)"
                                    :alt="'#' + sample.id"
                                />
                            </button>
                        </div>
                        <div aria-live="polite" class="space-y-2 pt-1 text-xs">
                            <div class="flex flex-wrap items-center justify-between gap-1">
                                <a
                                    class="font-medium text-teal-200 hover:underline"
                                    :href="resolvePhotoUrl(example.filename)"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    Photo #{{ example.id }} ↗
                                </a>
                                <span v-if="detail.passed && example.changes" class="text-slate-300">
                                    Photo XP {{ number(example.xp_before) }} → {{ number(example.xp_after) }}
                                </span>
                            </div>
                            <template v-if="detail.passed && example.changes">
                                <div v-for="(change, i) in example.changes" :key="i" class="grid gap-1">
                                    <div class="flex flex-wrap justify-between gap-x-2">
                                        <span class="text-slate-400">{{
                                            isLinkOnly(row) ? 'Restore link' : 'Old tag'
                                        }}</span>
                                        <span>{{ change.category }}/{{ row.old }} × {{ number(change.quantity) }}</span>
                                    </div>
                                    <div
                                        v-if="!isLinkOnly(row)"
                                        class="flex flex-wrap justify-between gap-x-2 font-semibold text-teal-200"
                                    >
                                        <span>New tag</span>
                                        <span
                                            >{{ row.destination_category || change.category }}/{{ row.new
                                            }}{{ row.type ? ' + ' + row.type : '' }} ×
                                            {{ number(change.quantity) }}</span
                                        >
                                    </div>
                                    <span v-if="change.picked_up !== null" class="text-slate-400"
                                        >{{ change.picked_up ? 'Picked up' : 'Not picked up' }} · unchanged</span
                                    >
                                </div>
                                <p v-if="example.other_records" class="text-slate-300">
                                    {{ number(example.other_records) }} other
                                    {{ example.other_records === 1 ? 'tag' : 'tags' }} unchanged
                                </p>
                            </template>
                        </div>
                    </section>
                    <p v-else-if="!moveDirty && !detail.samples.length" class="text-xs text-slate-400">
                        No verified public photos to display.
                    </p>
                    <template v-if="detail.impact && !moveDirty">
                        <div class="space-y-1 text-xs leading-5 text-slate-300">
                            <p>
                                {{
                                    isLinkOnly(row)
                                        ? 'Only missing links are updated.'
                                        : row.source_category
                                          ? 'Only matching tags move.'
                                          : 'The old tag is retired. Each tag keeps its category.'
                                }}
                                Image files, quantities, visibility and verification stay the same.
                            </p>
                            <p v-if="detail.impact.with_other_tags">
                                {{ number(detail.impact.with_other_tags) }}
                                {{ detail.impact.with_other_tags === 1 ? 'photo has' : 'photos have' }} other tags that
                                stay unchanged.
                            </p>
                            <p v-if="!detail.impact.xp_changed">
                                Rebuilding summaries leaves all photo scores unchanged.
                            </p>
                        </div>
                    </template>
                    <details v-if="detail.output && !detail.passed && !moveDirty" open>
                        <summary>Preview refused</summary>
                        <pre>{{ detail.output }}</pre>
                    </details>
                    <label v-if="canConfirm && customMove" class="block">
                        Type <strong>{{ target(row) }}</strong> to confirm your destination
                        <input class="control mt-1 w-full" v-model="typedDestination" autocomplete="off" />
                    </label>
                </template>
                <template v-else-if="reportedRun">
                    <template v-if="reportedRun.result">
                        <p>{{ completion(reportedRun.result) }}</p>
                        <p class="text-slate-300">
                            Quantities, pickup status and other tags were preserved. Image files, verification and
                            visibility stayed the same.
                        </p>
                        <p v-if="reportedRun.result.quick_tags">
                            {{ number(reportedRun.result.quick_tags) }} saved quick tags updated.
                        </p>
                    </template>
                    <details :open="!reportedRun.result">
                        <summary>Technical log</summary>
                        <pre>{{ reportedRun.output }}</pre>
                    </details>
                </template>
            </div>
            <footer
                v-if="error || (detail?.passed && !moveDirty)"
                class="shrink-0 space-y-3 border-t border-white/10 bg-slate-950/30 px-4 py-3 sm:px-5"
            >
                <p v-if="error" class="notice" role="alert">{{ error }}</p>
                <template v-if="detail?.passed && !moveDirty">
                    <p v-if="!store.apply_enabled" class="text-slate-300">
                        Preview only. Update Tags is available only in the local environment.
                    </p>
                    <p v-else-if="store.active" class="text-slate-300">Another migration is active.</p>
                    <div v-else-if="canConfirm" class="flex items-center justify-end gap-3">
                        <button class="action" :disabled="busy" @click="dialog.close()">Cancel</button>
                        <button
                            class="action primary"
                            :disabled="busy || (customMove && typedDestination !== target(row))"
                            @click="apply"
                        >
                            {{
                                busy && !paging
                                    ? 'Queueing…'
                                    : row.status === 'resume'
                                      ? 'Resume tag update'
                                      : row.repair_link || row.prepare_links?.length || row.prepare_type
                                        ? 'Apply'
                                        : 'Update Tags'
                            }}
                        </button>
                    </div>
                </template>
            </footer>
        </dialog>
    </main>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import {
    ArrowDownIcon,
    ArrowsUpDownIcon,
    ChevronLeftIcon,
    ChevronRightIcon,
    XMarkIcon,
} from '@heroicons/vue/24/outline';
import { useAdminTagsStore } from '@stores/adminTags';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';

const store = useAdminTagsStore();
const tabs = ['Needs attention', 'Catalogue', 'Migration history'];
const labels = {
    ready: 'Ready',
    resume: 'Resume',
    review: 'Review',
    disputed: 'Disputed',
    keep_key: 'Keep key',
    needs_category_move: 'Category move',
    destination_missing: 'Missing destination',
    xp_review: 'XP review',
    taxonomy_review: 'Taxonomy review',
};
const number = (value) => value.toLocaleString();
const sourceName = (item) => (item.source_category ? item.source_category + '/' : '') + (item.old ?? item.old_key);
const isLinkOnly = (item) =>
    item?.source_category && !item.destination_category && (item.old ?? item.old_key) === (item.new ?? item.new_key);
const target = (item) =>
    isLinkOnly(item)
        ? 'Repair link'
        : (item.destination_category ? item.destination_category + '/' : '') +
          (item.new || item.new_key || '—') +
          (item.type || item.type_key ? ' + ' + (item.type || item.type_key) : '') +
          (item.material ? ' + ' + item.material + ' (material)' : '');
const readyStatuses = ['ready', 'resume'];
const isReady = (item) => readyStatuses.includes(item.status);
const tone = (key) =>
    readyStatuses.includes(key)
        ? 'bg-teal-400/10 text-teal-200'
        : key === 'destination_missing'
          ? 'bg-rose-400/10 text-rose-200'
          : 'bg-amber-400/10 text-amber-200';
const loaded = ref(false);
const busy = ref(false);
const error = ref('');
const dialog = ref(null);
const detail = ref(null);
const run = ref(null);
const reportedRun = ref(null);
const exampleIndex = ref(0);
const example = computed(() => detail.value?.samples[exampleIndex.value]);
const pagination = computed(() => detail.value?.sample_pagination);
const pageRange = computed(() => {
    const { from, to, total } = pagination.value;
    return `${number(from)}–${number(to)} of ${number(total)}`;
});
const paging = ref(false);
function loadPage(page) {
    return request(async () => {
        paging.value = true;
        try {
            const result = await store.samples(row.value.id, page, customMove.value ? choice.value : undefined);
            if (!dialog.value?.open) return;
            exampleIndex.value = 0;
            detail.value.samples = result.samples;
            detail.value.sample_pagination = result.sample_pagination;
        } finally {
            paging.value = false;
        }
    });
}
const signed = (value) => (value > 0 ? '+' : '') + number(value);
function completion(result) {
    return `Updated ${number(result.records)} tag records covering ${number(result.items)} items. Rebuilt ${number(result.photos)} photo summaries. ${number(result.remaining)} old records remain.`;
}
const tab = ref(tabs[0]);
const search = ref('');
const category = ref('');
const status = ref('');
const row = computed(() => detail.value?.row);
const additionalLinks = (item) =>
    (item.prepare_links ?? []).filter(
        (category) =>
            item.destination_category !== category && !item.categories.some((part) => part.category === category)
    );
function linkStatus(category) {
    if (row.value.prepare_object && row.value.prepare_links?.includes(category))
        return 'Create object and link on Apply';
    if (row.value.prepare_links?.includes(category)) return 'Create link on Apply';
    const linked = store.catalogue.some((link) => link.category === category && link.object === row.value.new);
    return linked ? 'Use existing link' : 'Destination link missing';
}
const recommended = ref(null);
const choice = ref({});
const typedDestination = ref('');
const editingMove = ref(false);
const moveDirty = ref(false);
const moveCategories = computed(() =>
    [...new Set(store.catalogue.map((link) => link.category))]
        .filter((name) => name !== row.value.source_category && name !== 'unclassified')
        .sort()
);
const moveLinks = computed(() =>
    store.catalogue
        .filter((link) => link.category === choice.value.category)
        .sort((a, b) => a.object.localeCompare(b.object))
);
const moveTypes = computed(() => moveLinks.value.find((link) => link.object === choice.value.object)?.types || []);
const customMove = computed(
    () =>
        row.value?.source_category &&
        !row.value.move_locked &&
        (choice.value.category !== recommended.value.destination_category ||
            choice.value.object !== recommended.value.new ||
            choice.value.type !== recommended.value.type)
);
const mapping = computed(() => {
    const item = row.value ?? reportedRun.value;
    if (!item) return null;
    const category = item.categories?.length === 1 ? item.categories[0].category : null;
    const selected = row.value && moveDirty.value ? choice.value : null;
    const undecided = item.status === 'disputed' || !(item.new || item.new_key);
    return {
        from: item.source_category || category,
        old: item.old ?? item.old_key,
        to: undecided ? null : (selected?.category ?? item.destination_category ?? category ?? item.source_category),
        next: undecided ? 'Undecided' : selected ? selected.object || 'Choose object' : (item.new ?? item.new_key),
        type: undecided ? null : selected ? selected.type : (item.type ?? item.type_key),
    };
});
const canConfirm = computed(() => detail.value.preview && !moveDirty.value && store.apply_enabled && !store.active);
const xpChange = computed(() => signed(row.value.xp_delta));
const impact = computed(() => ({
    Records: row.value.records,
    Photos: detail.value.photos,
    Items: row.value.items,
}));
const totals = computed(() => ({
    'Objects to review': store.rows.length,
    'Missing links': store.rows.reduce((n, r) => n + r.categories.filter((c) => c.missing).length, 0),
    'Broken records': store.rows.reduce((n, r) => n + r.broken, 0),
    'Retired objects': store.completed.length,
}));
function affectedCategories(item) {
    if (item.source_category && item.destination_category) {
        return [item.source_category, item.destination_category];
    }
    const sources = item.categories
        .filter((part) => part.missing || isReady(item))
        .map((part) => part.category || 'Unknown');
    return [...sources, ...additionalLinks(item)];
}
function categoryNames(item) {
    const names = affectedCategories(item);
    if (item.source_category && item.destination_category) return names.join(' → ');
    const additions = additionalLinks(item);
    return names.map((name) => (additions.includes(name) ? name + ' (new)' : name)).join(', ');
}
const categories = computed(() =>
    [...new Set([...store.catalogue.map((r) => r.category), ...store.rows.flatMap(affectedCategories)])].sort()
);
const statuses = computed(() => [...new Set(store.rows.map((r) => r.status))].sort());
const history = computed(() => [
    ...store.history.map((r) => ({ ...r, old: r.old_key, new: r.new_key, type: r.type_key, date: r.created_at })),
    ...store.completed
        .filter((r) => !store.history.some((h) => h.old_key === r.old && h.state === 'succeeded'))
        .map((r) => ({ ...r, state: 'Retired', date: r.retired_at })),
]);
const recommendation = (item) => (item.status === 'disputed' || !item.new ? null : target(item));
const tableColumns = {
    [tabs[0]]: [
        { key: 'old', label: 'Object' },
        { key: 'category', label: 'Category', value: categoryNames },
        { key: 'broken', label: 'Broken records', desc: true },
        { key: 'new', label: 'Recommended', value: recommendation },
        { key: 'status', label: 'Status', value: (item) => labels[item.status] },
    ],
    [tabs[1]]: [
        { key: 'object', label: 'Object' },
        { key: 'category', label: 'Category' },
        { key: 'types', label: 'Permitted types', value: (item) => item.types.join(', ') },
        { key: 'records', label: 'Records', desc: true },
        { key: 'items', label: 'Items', desc: true },
    ],
    [tabs[2]]: [
        { key: 'old', label: 'Source', value: sourceName },
        { key: 'new', label: 'Replacement', value: target },
        { key: 'date', label: 'Date', value: (item) => Date.parse(item.date), desc: true },
        { key: 'admin_id', label: 'Operator' },
        { key: 'state', label: 'State' },
    ],
};
const columns = computed(() => tableColumns[tab.value]);
const sorts = ref({
    [tabs[0]]: { key: 'broken', desc: true },
    [tabs[1]]: { key: 'records', desc: true },
    [tabs[2]]: { key: 'date', desc: true },
});
const sort = computed(() => sorts.value[tab.value]);
function sortColumn(key) {
    const column = columns.value.find((column) => column.key === key);
    sorts.value[tab.value] = { key, desc: sort.value.key === key ? !sort.value.desc : !!column.desc };
}
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
const emptySortValue = (value) => value == null || value === '' || Number.isNaN(value);
const filtered = computed(() => {
    const { key, desc } = sort.value;
    const column = columns.value.find((column) => column.key === key);
    const value = column.value ?? ((item) => item[key]);
    return [...matchingRows.value].sort((a, b) => {
        const left = value(a);
        const right = value(b);
        if (emptySortValue(left) || emptySortValue(right)) {
            return Number(emptySortValue(left)) - Number(emptySortValue(right));
        }
        const difference = typeof left === 'number' ? left - right : collator.compare(left, right);
        return desc ? -difference : difference;
    });
});
const matchingRows = computed(() => {
    const matches = (values) => values.join(' ').toLowerCase().includes(search.value.toLowerCase());
    if (tab.value === tabs[2]) return history.value.filter((r) => matches([r.old, r.new, r.type, r.state]));
    if (tab.value === tabs[1])
        return store.catalogue.filter(
            (r) => (!category.value || r.category === category.value) && matches([r.object, r.category, ...r.types])
        );
    return store.rows.filter((r) => {
        const names = affectedCategories(r);
        return (
            (!status.value || status.value === r.status) &&
            (!category.value || names.includes(category.value)) &&
            matches([r.old, r.new, r.type, ...names])
        );
    });
});
const moved = computed(() => Math.max(0, run.value.total_rows - run.value.remaining));
const canRecover = computed(() => store.apply_enabled && run.value.recoverable);

function selectTab(label) {
    tab.value = label;
    search.value = category.value = status.value = '';
}

let timer;
let disposed = false;
async function request(action) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await action();
    } catch (e) {
        error.value = e.response?.data?.message || 'Request failed. Refresh to check the latest status.';
    } finally {
        busy.value = false;
    }
}

function schedule() {
    clearTimeout(timer);
    if (!disposed && store.active) timer = setTimeout(poll, 4000);
}
async function load() {
    await store.refresh();
    loaded.value = true;
    if (store.active) run.value = store.active;
    else if (run.value?.active) run.value = null;
    schedule();
}
function refresh() {
    return request(load);
}
async function updateRun(data) {
    run.value = data;
    store.active = data.active ? data : null;
    if (!data.active) await load();
    else schedule();
}
async function poll() {
    if (!store.active || disposed) return;
    if (busy.value) return schedule();
    const id = store.active.id;
    try {
        const data = await store.status(id);
        if (!disposed && store.active?.id === id) await updateRun(data);
    } catch {
        error.value = 'Progress unavailable. Refresh to retry.';
    }
}
function inspect(item) {
    return request(async () => {
        exampleIndex.value = 0;
        detail.value = await store.inspect(item.id);
        editingMove.value = row.value.status === 'destination_missing';
        recommended.value = item;
        choice.value = { category: row.value.destination_category, object: row.value.new, type: row.value.type };
        moveDirty.value = false;
        typedDestination.value = '';
        dialog.value?.showModal();
    });
}
function invalidateMove() {
    typedDestination.value = '';
    moveDirty.value = true;
    detail.value.preview = null;
    error.value = '';
}
function changeCategory() {
    choice.value.object = '';
    choice.value.type = null;
    invalidateMove();
}
function resetMove() {
    const item = recommended.value;
    choice.value = { category: item.destination_category, object: item.new, type: item.type };
    invalidateMove();
}
function refreshPreview() {
    return request(async () => {
        const result = await store.inspect(row.value.id, choice.value);
        if (!dialog.value?.open) return;
        exampleIndex.value = 0;
        detail.value = result;
        editingMove.value = !result.passed;
        moveDirty.value = false;
    });
}
function apply() {
    return request(async () => {
        const result = await store.confirm(detail.value.preview);
        dialog.value.close();
        await updateRun(result);
    });
}
function recover() {
    return request(async () => updateRun(await store.recover(run.value.id)));
}
function report(id) {
    return request(async () => {
        reportedRun.value = await store.status(id);
        dialog.value?.showModal();
    });
}
onMounted(refresh);
onUnmounted(() => {
    disposed = true;
    clearTimeout(timer);
    store.$reset();
});
</script>

<style scoped>
.tags-page {
    overflow-wrap: anywhere;
}
.action {
    @apply rounded-lg border border-white/15 bg-white/5 px-3 py-1.5 text-sm font-medium text-slate-100 hover:border-teal-300/50 hover:bg-teal-400/10 disabled:cursor-not-allowed disabled:opacity-50;
}
.page-button {
    @apply rounded-md border border-white/10 p-1.5 hover:bg-white/10 disabled:cursor-not-allowed disabled:opacity-30;
}
.primary {
    @apply bg-teal-300 py-2.5 font-semibold text-slate-950 hover:bg-teal-200;
}
.control {
    @apply rounded-lg border border-white/15 bg-slate-900 px-3 py-2 text-sm text-white focus:border-teal-300;
}
.badge {
    @apply inline-block rounded-md px-2 py-1 text-xs font-medium;
}
.notice {
    @apply rounded-lg bg-amber-400/10 px-4 py-3 text-sm text-amber-100;
}
table {
    @apply w-full text-left text-sm;
}
th {
    @apply bg-white/5 px-4 py-3 text-xs font-medium text-slate-400;
}
td {
    @apply border-t border-white/10 px-4 py-3 text-slate-200 tabular-nums;
}
tbody tr:hover {
    @apply bg-white/[0.03];
}
summary {
    @apply cursor-pointer text-teal-200;
}
pre {
    @apply mt-3 max-h-72 overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3 text-xs text-slate-200;
}
@media (max-width: 639px) {
    thead {
        display: none;
    }
    table,
    tbody,
    tr {
        display: block;
    }
    tr {
        @apply space-y-2 border-b border-white/10 p-4;
    }
    td {
        @apply flex items-center justify-between gap-3 border-none p-0 text-right;
    }
    td[data-label]::before {
        content: attr(data-label);
        @apply shrink-0 text-left text-xs text-slate-400;
    }
    td:first-child {
        @apply text-left font-semibold text-white;
    }
    td .action {
        width: 100%;
    }
}
</style>
