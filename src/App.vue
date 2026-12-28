<template>
	<NcContent app-name="filemetadata">
		<NcAppNavigation aria-label="Metadata">
			<template #list>
				<NcAppNavigationItem name="All files" href="#" :active="view.type === 'files'">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFileMultipleOutline" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-if="people.length" name="People" href="#people" :active="view.type === 'people' || view.type === 'person'">
					<template #icon>
						<NcIconSvgWrapper :path="mdiAccountMultipleOutline" />
					</template>
					<template #counter>
						<NcCounterBubble :count="people.length" />
					</template>
				</NcAppNavigationItem>
				<template v-if="tags.length">
					<NcAppNavigationCaption name="Tags" />
					<TagItem v-for="tag in tags" :key="tag.path" :tag="tag" :current="view.type === 'tag' ? view.path : ''" />
				</template>
				<template v-for="section in labelSections" :key="section.kind">
					<NcAppNavigationCaption :name="section.title" />
					<NcAppNavigationItem
						v-for="{ value, name, count } in section.entries"
						:key="`${section.kind}-${value}`"
						:name="name"
						:href="`#label/${section.kind}/${value}`"
						:active="view.type === 'label' && view.kind === section.kind && view.value === value">
						<template #icon>
							<span v-if="section.kind === 'color'" class="swatch" :style="{ background: COLORS[value] }" />
							<NcIconSvgWrapper v-else :path="section.icon" />
						</template>
						<template #counter>
							<NcCounterBubble :count="count" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template #footer>
				<ul class="footer">
					<NcAppNavigationItem name="Settings" @click.prevent="settingsOpen = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiCogOutline" />
						</template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>

		<NcAppContent :page-heading="title">
			<div class="page">
				<div class="page__header">
					<NcButton v-if="view.type === 'person'" href="#people" variant="tertiary" aria-label="Back to all people">
						<template #icon>
							<NcIconSvgWrapper :path="mdiArrowLeft" directional />
						</template>
					</NcButton>
					<h2>{{ title }}</h2>
				</div>
				<NcNoteCard v-if="error" type="error" :text="error" />
				<NcLoadingIcon v-else-if="loading" :size="48" />
				<PeopleGrid v-else-if="view.type === 'people'" :people="people" />
				<FileGrid v-else-if="view.type !== 'files' || files.length" :files="files" @open="openFile = $event" />
				<NcEmptyContent
					v-else
					name="No metadata yet"
					description="Choose a folder, or ask the person who manages the shared folder to do so. New files appear after the next background job.">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFileMultipleOutline" />
					</template>
					<template #action>
						<NcButton variant="primary" @click="settingsOpen = true">
							Open settings
						</NcButton>
					</template>
				</NcEmptyContent>
			</div>
		</NcAppContent>

		<FileViewer v-if="openFile !== null" :file-id="openFile" @close="openFile = null" />
		<SettingsDialog v-model:open="settingsOpen" />
	</NcContent>
</template>

<script setup>
import { mdiAccountMultipleOutline, mdiArrowLeft, mdiCogOutline, mdiFileMultipleOutline } from '@mdi/js'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FileGrid from './FileGrid.vue'
import FileViewer from './FileViewer.vue'
import PeopleGrid from './PeopleGrid.vue'
import SettingsDialog from './SettingsDialog.vue'
import TagItem from './TagItem.vue'
import { getFiles, getFilesOfPerson, getFilesWithLabel, getFilesWithTag, getLabels, getPeople, getTags } from './api.js'
import { COLORS, displayName, LABELS, tagTitle, tagTree } from './labels.js'

// Shallow, so that load() can compare the objects themselves
const view = shallowRef(parseHash())
const people = ref([])
const tags = ref([])
const labels = ref({})
const files = shallowRef([])
const loading = ref(true)
const error = ref('')
const openFile = ref(null)
const settingsOpen = ref(false)

const title = computed(() => ({
	files: () => 'All files',
	people: () => 'People',
	person: () => displayName(view.value.name),
	tag: () => tagTitle(view.value.path),
	label: () => `${LABELS[view.value.kind].title}: ${LABELS[view.value.kind].values[view.value.value]}`,
})[view.value.type]())

const labelSections = computed(() => Object.entries(LABELS).map(([kind, { title, icon, values }]) => ({
	kind,
	title,
	icon,
	entries: Object.entries(labels.value[kind] ?? {})
		.map(([value, count]) => ({ value: Number(value), name: values[value], count }))
		// Best rating first
		.sort((a, b) => kind === 'rating' ? b.value - a.value : a.value - b.value),
})).filter(({ entries }) => entries.length > 0))

/** The address decides what is shown, so that links and the back button work */
function parseHash() {
	const [type, ...rest] = location.hash.slice(1).split('/')
	if ((type === 'person' || type === 'tag') && rest.length) {
		try {
			return { type, [type === 'tag' ? 'path' : 'name']: decodeURIComponent(rest.join('/')) }
		} catch {
			return { type: 'files' }
		}
	}
	if (type === 'label' && LABELS[rest[0]]?.values[rest[1]]) {
		return { type, kind: rest[0], value: Number(rest[1]) }
	}
	return { type: type === 'people' ? type : 'files' }
}

async function loadOverview() {
	const [newPeople, newTags, newLabels] = await Promise.all([getPeople(), getTags(), getLabels()])
	people.value = newPeople
	tags.value = tagTree(newTags)
	labels.value = newLabels
}

const loadFiles = {
	files: getFiles,
	people: () => [],
	person: ({ name }) => getFilesOfPerson(name),
	tag: ({ path }) => getFilesWithTag(path),
	label: ({ kind, value }) => getFilesWithLabel(kind, value),
}

async function load() {
	const current = view.value = parseHash()
	openFile.value = null
	loading.value = true
	error.value = ''
	try {
		// The start page also refreshes the sidebar
		const [newFiles] = await Promise.all([
			loadFiles[current.type](current),
			current.type === 'files' || current.type === 'people' ? loadOverview() : null,
		])
		// Something else may have been opened in the meantime
		if (view.value === current) {
			files.value = newFiles
		}
	} catch (e) {
		if (view.value === current) {
			error.value = e.message
		}
	} finally {
		if (view.value === current) {
			loading.value = false
		}
	}
}

onMounted(() => {
	window.addEventListener('hashchange', load)
	load()
	if (view.value.type !== 'files' && view.value.type !== 'people') {
		loadOverview().catch((e) => { error.value = e.message })
	}
})
onBeforeUnmount(() => window.removeEventListener('hashchange', load))
</script>

<style scoped>
.page {
	padding: 8px 24px 48px;
}

.page__header {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: var(--default-clickable-area);
	margin-block-end: 16px;
	/* Next to the button that toggles the sidebar */
	padding-inline-start: 28px;
}

.page__header h2 {
	margin: 0;
	overflow-wrap: anywhere;
}

.footer {
	padding: 8px;
}

.swatch {
	width: 16px;
	height: 16px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: 50%;
}
</style>
