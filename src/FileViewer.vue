<template>
	<NcModal label-id="fmd-file-name" size="large" @close="$emit('close')">
		<div class="viewer">
			<h2 id="fmd-file-name">
				{{ file?.name ?? 'File' }}
			</h2>
			<NcNoteCard v-if="failed" type="error" text="This file is not available." />
			<NcLoadingIcon v-else-if="!file" :size="48" />
			<template v-else>
				<div class="stage">
					<img :src="previewUrl(fileId, 2048)" :alt="file.name">
					<span
						v-for="face in file.faces.filter(({ w }) => w > 0)"
						:key="face.id"
						class="box"
						:title="displayName(face.name)"
						:style="{ left: percent(face.x), top: percent(face.y), width: percent(face.w), height: percent(face.h) }">
						<span>{{ displayName(face.name) }}</span>
					</span>
				</div>
				<div v-if="file.faces.length" class="row">
					<NcButton v-for="face in file.faces" :key="face.id" :href="personHash(face.name)" @click="$emit('close')">
						{{ displayName(face.name) }}
					</NcButton>
				</div>
				<div v-if="file.tags.length" class="row">
					<NcButton v-for="path in file.tags" :key="path" :href="tagHash(path)" @click="$emit('close')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTagOutline" />
						</template>
						{{ tagTitle(path) }}
					</NcButton>
				</div>
				<dl>
					<template v-for="[name, value] in details" :key="name">
						<dt>{{ name }}</dt>
						<dd>{{ value }}</dd>
					</template>
				</dl>
				<div class="row">
					<NcButton :href="fileUrl(fileId)" variant="tertiary">
						Show in Files
					</NcButton>
				</div>
			</template>
		</div>
	</NcModal>
</template>

<script setup>
import { mdiTagOutline } from '@mdi/js'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { fileUrl, getFile, previewUrl } from './api.js'
import { DETAILS, displayName, formatDate, formatSize, LABELS, personHash, tagHash, tagTitle } from './labels.js'

const props = defineProps({ fileId: { type: Number, required: true } })
defineEmits(['close'])

const file = ref(null)
const failed = ref(false)
const percent = (share) => share * 100 + '%'
const details = computed(() => {
	const { details, labels, mime, size, modified } = file.value
	return [
		...Object.entries(DETAILS)
			.filter(([key]) => details[key])
			.map(([key, name]) => [name, key === 'created' ? formatDate(details[key]) : [details[key]].flat().join(', ')]),
		...Object.entries(LABELS)
			.filter(([kind]) => labels[kind])
			.map(([kind, { title, values }]) => [title, values[labels[kind]]]),
		['Type', mime],
		['Size', formatSize(size)],
		['Modified', formatDate(modified * 1000)],
	]
})

onMounted(async () => {
	try {
		file.value = await getFile(props.fileId)
	} catch {
		failed.value = true
	}
})
</script>

<style scoped>
.viewer {
	display: grid;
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
	/* File type icons are tiny */
	min-height: 96px;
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

dl {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
}

dt,
dd {
	padding: 0;
	text-align: start;
}

dt {
	color: var(--color-text-maxcontrast);
}

dd {
	margin: 0;
	overflow-wrap: anywhere;
	white-space: pre-line;
}

.row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 16px;
}
</style>
