<template>
	<NcModal label-id="pph-photo-name" size="full" @close="$emit('close')">
		<div class="layout" :class="{ 'layout--details': photo }">
			<div class="viewer">
				<h2 id="pph-photo-name">
					{{ photo?.name ?? 'Photo' }}
				</h2>
				<NcNoteCard v-if="failed" type="error" text="This photo is not available." />
				<NcLoadingIcon v-else-if="!photo" :size="48" />
				<template v-else>
					<div class="stage">
						<img :src="previewUrl(photo.fileId, 2048)" :alt="photo.name">
						<span
							v-for="face in photo.faces.filter(({ w }) => w > 0)"
							:key="face.id"
							class="box"
							:title="displayName(face.name)"
							:style="{ left: percent(face.x), top: percent(face.y), width: percent(face.w), height: percent(face.h) }">
							<span>{{ displayName(face.name) }}</span>
						</span>
					</div>
					<div v-if="photo.tags.length" class="row">
						<NcButton v-for="path in photo.tags" :key="path" :href="tagHash(path)" @click="$emit('close')">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTagOutline" />
							</template>
							{{ tagTitle(path) }}
						</NcButton>
					</div>
					<div class="row">
						<span v-for="label in labels" :key="label">{{ label }}</span>
						<NcButton :href="fileUrl(photo.fileId)" variant="tertiary">
							Show in Files
						</NcButton>
					</div>
				</template>
			</div>
			<aside v-if="photo" aria-label="Details">
				<section v-if="photo.faces.length">
					<h3>People</h3>
					<ul class="faces">
						<li v-for="face in photo.faces" :key="face.id">
							<a :href="personHash(face.name)" @click="$emit('close')">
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
				<section v-if="photo.group.length > 1">
					<h3>Files with this name</h3>
					<ul class="files">
						<li v-for="{ id, name } in photo.group" :key="id">
							<button type="button" :aria-current="id === photo.fileId ? 'true' : undefined" @click="load(id)">
								<img :src="previewUrl(id, 256)" alt="">
								<span>{{ name }}</span>
							</button>
						</li>
					</ul>
				</section>
			</aside>
		</div>
	</NcModal>
</template>

<script setup>
import { mdiTagOutline } from '@mdi/js'
import { getCanonicalLocale } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FaceCrop from './FaceCrop.vue'
import { fileUrl, getPhoto, previewUrl } from './api.js'
import { displayName, LABELS, personHash, tagHash, tagTitle } from './labels.js'

const props = defineProps({ fileId: { type: Number, required: true } })
defineEmits(['close'])

const photo = ref(null)
const failed = ref(false)
const date = computed(() => {
	const { taken, changed } = photo.value
	return new Date((taken ?? changed) * 1000).toLocaleString(getCanonicalLocale(), {
		dateStyle: 'full',
		timeStyle: 'short',
		// The time on the camera's clock, wherever that was
		timeZone: taken === null ? undefined : 'UTC',
	})
})
const percent = (share) => share * 100 + '%'
const labels = computed(() => Object.entries(LABELS)
	.filter(([kind]) => photo.value.labels[kind])
	.map(([kind, { title, values }]) => `${title}: ${values[photo.value.labels[kind]]}`))

let latest
async function load(id) {
	latest = id
	try {
		const loaded = await getPhoto(id)
		// Another one may have been chosen in the meantime
		if (latest === id) {
			photo.value = loaded
			failed.value = false
		}
	} catch {
		if (latest === id) {
			failed.value = true
		}
	}
}

onMounted(() => load(props.fileId))
</script>

<style scoped>
.layout--details {
	display: grid;
	grid-template-columns: minmax(0, 1fr) 260px;
	min-height: 100%;
}

aside {
	display: grid;
	align-content: start;
	gap: 16px;
	/* Room for the button that closes the dialog */
	padding: var(--default-clickable-area) 16px 16px;
	border-inline-start: 1px solid var(--color-border);
}

aside h3 {
	margin: 0 0 4px;
	font-size: 16px;
}

aside p {
	margin: 0;
	overflow-wrap: anywhere;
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

.files {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
	gap: 8px;
}

aside button {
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

aside button:hover {
	background: var(--color-background-hover);
}

aside button[aria-current] {
	border-color: var(--color-primary-element);
}

aside img {
	width: 100%;
	aspect-ratio: 4 / 3;
	border-radius: var(--border-radius);
	object-fit: contain;
	background: var(--color-background-dark);
}

@media (max-width: 700px) {
	.layout--details {
		grid-template-columns: minmax(0, 1fr);
		min-height: 0;
	}

	aside {
		padding-block-start: 16px;
		border-block-start: 1px solid var(--color-border);
		border-inline-start: 0;
	}
}

.viewer {
	display: grid;
	align-content: start;
	gap: 12px;
	padding: 16px;
}

h2 {
	margin: 0;
	/* Room for the button that closes the dialog */
	padding-inline-end: var(--default-clickable-area);
	font-size: 20px;
	overflow-wrap: anywhere;
}

.stage {
	position: relative;
	width: fit-content;
	margin: auto;
}

.stage img {
	display: block;
	max-width: 100%;
	max-height: 60vh;
}

.box {
	position: absolute;
	border: 2px solid #fff;
	border-radius: 4px;
	box-shadow: 0 0 0 1px #000;
}

.box > span {
	position: absolute;
	top: 100%;
	inset-inline-start: 0;
	padding: 0 4px;
	background: rgb(0 0 0 / 70%);
	color: #fff;
	white-space: nowrap;
	opacity: 0;
}

.box:hover > span {
	opacity: 1;
}

.row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 16px;
}
</style>
