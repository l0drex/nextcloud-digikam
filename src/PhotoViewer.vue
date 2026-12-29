<template>
	<NcModal class="photo-viewer" label-id="pph-photo-name" size="full" disable-swipe @close="$emit('close')">
		<div class="layout" :class="{ 'layout--collapsed': collapsed }">
			<div class="main" @touchstart.passive="onTouchStart" @touchend.passive="onTouchEnd">
				<PhotoStage
					:file-id="current"
					:name="photo?.name ?? ''"
					:faces="photo?.fileId === current ? photo.faces : []"
					:highlighted="highlighted"
					:neighbors="neighbors" />
				<NcNoteCard v-if="failed" class="failed" type="error" text="This photo is not available." />
				<NcButton v-if="previous !== undefined" class="previous" aria-label="Previous photo" @click="$emit('open', previous)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiChevronLeft" />
					</template>
				</NcButton>
				<NcButton v-if="next !== undefined" class="next" aria-label="Next photo" @click="$emit('open', next)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiChevronRight" />
					</template>
				</NcButton>
			</div>
			<NcButton
				class="toggle"
				:aria-label="collapsed ? 'Open sidebar' : 'Close sidebar'"
				:title="collapsed ? 'Open sidebar' : 'Close sidebar'"
				:aria-expanded="collapsed ? 'false' : 'true'"
				aria-controls="pph-photo-details"
				@click="toggle">
				<template #icon>
					<NcIconSvgWrapper :path="mdiDockRight" directional />
				</template>
			</NcButton>
			<aside v-show="!collapsed" id="pph-photo-details" aria-label="Details">
				<h2 id="pph-photo-name">
					{{ photo?.name ?? 'Photo' }}
				</h2>
				<template v-if="photo">
					<section v-if="photo.faces.length">
						<h3>People</h3>
						<ul class="faces">
							<li v-for="face in photo.faces" :key="face.id">
								<a
									:href="personHash(face.name)"
									@mouseenter="highlighted = face.id"
									@mouseleave="highlighted = null"
									@focus="highlighted = face.id"
									@blur="highlighted = null"
									@click="$emit('close')">
									<FaceCrop :face="face" />
									<span>{{ displayName(face.name) }}</span>
								</a>
							</li>
						</ul>
					</section>
					<section>
						<h3>{{ photo.taken === null ? 'File changed' : 'Date taken' }}</h3>
						<p>{{ date }}</p>
					</section>
					<section v-if="photo.camera">
						<h3>Camera</h3>
						<p>{{ photo.camera }}</p>
					</section>
					<section v-if="photo.lens">
						<h3>Lens</h3>
						<p>{{ photo.lens }}</p>
					</section>
					<section v-for="{ title, value } in labels" :key="title">
						<h3>{{ title }}</h3>
						<p>{{ value }}</p>
					</section>
					<section v-if="photo.tags.length">
						<h3>Tags</h3>
						<div class="tags">
							<NcButton v-for="path in photo.tags" :key="path" :href="tagHash(path)" @click="$emit('close')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiTagOutline" />
								</template>
								{{ tagTitle(path) }}
							</NcButton>
						</div>
					</section>
					<section v-if="photo.group.length > 1">
						<h3>Files with this name</h3>
						<ul class="files">
							<li v-for="{ id, name } in photo.group" :key="id">
								<button type="button" :aria-current="id === current ? 'true' : undefined" @click="current = id">
									<span class="file"><PreviewImage :file-id="id" /></span>
									<span>{{ name }}</span>
								</button>
							</li>
						</ul>
					</section>
				</template>
			</aside>
		</div>
	</NcModal>
</template>

<script setup>
import { mdiChevronLeft, mdiChevronRight, mdiDockRight, mdiTagOutline } from '@mdi/js'
import { getCanonicalLocale } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FaceCrop from './FaceCrop.vue'
import PhotoStage from './PhotoStage.vue'
import PreviewImage from './PreviewImage.vue'
import { getPhoto } from './api.js'
import { displayName, LABELS, personHash, tagHash, tagTitle } from './labels.js'

const COLLAPSED = 'prophoto-details-collapsed'

const props = defineProps({
	fileId: { type: Number, required: true },
	/** Ids of all photos to step through, in order */
	fileIds: { type: Array, required: true },
})
const emit = defineEmits(['close', 'open'])

/** The file that is shown, which can be another one with the same name */
const current = ref(props.fileId)
const photo = ref(null)
const failed = ref(false)
/** Id of the face that is pointed at in the sidebar */
const highlighted = ref(null)
const collapsed = ref(localStorage.getItem(COLLAPSED) === 'true')

const index = computed(() => props.fileIds.indexOf(props.fileId))
const previous = computed(() => props.fileIds[index.value - 1])
const next = computed(() => index.value < 0 ? undefined : props.fileIds[index.value + 1])
const neighbors = computed(() => [next.value, previous.value].filter((id) => id !== undefined))

const labels = computed(() => Object.entries(LABELS)
	.filter(([kind]) => photo.value.labels[kind])
	.map(([kind, { title, values }]) => ({ title, value: values[photo.value.labels[kind]] })))
const date = computed(() => {
	const { taken, changed } = photo.value
	return new Date((taken ?? changed) * 1000).toLocaleString(getCanonicalLocale(), {
		dateStyle: 'full',
		timeStyle: 'short',
		// The time on the camera's clock, wherever that was
		timeZone: taken === null ? undefined : 'UTC',
	})
})

function toggle() {
	collapsed.value = !collapsed.value
	localStorage.setItem(COLLAPSED, collapsed.value)
}

function step(fileId) {
	if (fileId !== undefined) {
		emit('open', fileId)
	}
}

function onKey(event) {
	if (event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) {
		return
	}
	if (event.key === 'ArrowLeft') {
		step(previous.value)
	} else if (event.key === 'ArrowRight') {
		step(next.value)
	}
}

let touch = null
function onTouchStart({ touches }) {
	touch = touches.length === 1 ? { x: touches[0].clientX, y: touches[0].clientY } : null
}
function onTouchEnd({ changedTouches: [end] }) {
	if (!touch) {
		return
	}
	const x = end.clientX - touch.x
	const y = end.clientY - touch.y
	touch = null
	if (Math.abs(x) > 60 && Math.abs(x) > 2 * Math.abs(y)) {
		step(x > 0 ? previous.value : next.value)
	}
}

watch(() => props.fileId, (fileId) => { current.value = fileId })
watch(current, async (fileId) => {
	highlighted.value = null
	failed.value = false
	try {
		const loaded = await getPhoto(fileId)
		// Another one may have been opened in the meantime
		if (current.value === fileId) {
			photo.value = loaded
		}
	} catch {
		if (current.value === fileId) {
			failed.value = true
		}
	}
}, { immediate: true })

onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<style scoped>
.layout {
	position: relative;
	display: grid;
	grid-template: minmax(0, 1fr) / minmax(0, 1fr) 280px;
	height: 100%;
}

.layout--collapsed {
	grid-template-columns: minmax(0, 1fr);
}

.main {
	position: relative;
	display: grid;
	grid-template: minmax(0, 1fr) / minmax(0, 1fr);
}

.previous,
.next {
	position: absolute;
	inset-block-start: calc(50% - var(--default-clickable-area) / 2);
	opacity: 0;
	transition: opacity 100ms;
}

.previous {
	left: 8px;
}

.next {
	right: 8px;
}

.main:hover > .previous,
.main:hover > .next,
.previous:focus-visible,
.next:focus-visible {
	opacity: 1;
}

.failed {
	position: absolute;
	inset-block-start: 8px;
	inset-inline: 16px;
}

/* Next to the button that closes the dialog */
.toggle {
	position: absolute;
	z-index: 1;
	inset-block-start: 4px;
	inset-inline-end: calc(var(--default-clickable-area) + 12px);
}

/* It can be on top of the photo */
.photo-viewer :deep(.modal-container__close) {
	background: var(--color-main-background);
}

aside {
	display: grid;
	align-content: start;
	gap: 16px;
	overflow: auto;
	padding: calc(var(--default-clickable-area) + 12px) 16px 16px;
	border-inline-start: 1px solid var(--color-border);
}

h2,
h3,
p {
	margin: 0;
	overflow-wrap: anywhere;
}

h2 {
	font-size: 18px;
}

h3 {
	margin-block-end: 4px;
	font-size: 16px;
}

.faces {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(64px, 1fr));
	gap: 8px;
}

.faces a {
	display: grid;
	gap: 4px;
	text-align: center;
	overflow-wrap: anywhere;
}

.tags {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.files {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
	gap: 8px;
}

.files button {
	display: grid;
	gap: 4px;
	width: 100%;
	height: auto;
	margin: 0;
	padding: 6px;
	border: 2px solid transparent;
	border-radius: var(--border-radius-large);
	background: none;
	font-weight: normal;
	overflow-wrap: anywhere;
	white-space: normal;
}

.files button:hover {
	background: var(--color-background-hover);
}

.files button[aria-current] {
	border-color: var(--color-primary-element);
}

.file {
	display: block;
	overflow: hidden;
	aspect-ratio: 4 / 3;
	border-radius: var(--border-radius);
	background: var(--color-background-dark);
}

.file img {
	display: block;
	width: 100%;
	height: 100%;
	object-fit: contain;
}

/* There is no hovering on touch screens, but swiping works */
@media (max-width: 700px) {
	.layout:not(.layout--collapsed) {
		grid-template: 65vh auto / minmax(0, 1fr);
		height: auto;
	}

	aside {
		padding-block-start: 16px;
		border-block-start: 1px solid var(--color-border);
		border-inline-start: 0;
	}
}
</style>
