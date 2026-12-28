<template>
	<NcModal label-id="pph-photo-name" size="large" @close="$emit('close')">
		<div class="viewer">
			<h2 id="pph-photo-name">
				{{ photo?.name ?? 'Photo' }}
			</h2>
			<NcNoteCard v-if="failed" type="error" text="This photo is not available." />
			<NcLoadingIcon v-else-if="!photo" :size="48" />
			<template v-else>
				<div class="stage">
					<img :src="previewUrl(fileId, 2048)" :alt="photo.name">
					<span
						v-for="face in photo.faces.filter(({ w }) => w > 0)"
						:key="face.id"
						class="box"
						:title="displayName(face.name)"
						:style="{ left: percent(face.x), top: percent(face.y), width: percent(face.w), height: percent(face.h) }">
						<span>{{ displayName(face.name) }}</span>
					</span>
				</div>
				<div v-if="photo.faces.length" class="row">
					<NcButton v-for="face in photo.faces" :key="face.id" :href="personHash(face.name)" @click="$emit('close')">
						{{ displayName(face.name) }}
					</NcButton>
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
import { fileUrl, getPhoto, previewUrl } from './api.js'
import { displayName, LABELS, personHash, tagHash, tagTitle } from './labels.js'

const props = defineProps({ fileId: { type: Number, required: true } })
defineEmits(['close'])

const photo = ref(null)
const failed = ref(false)
const percent = (share) => share * 100 + '%'
const labels = computed(() => Object.entries(LABELS)
	.filter(([kind]) => photo.value.labels[kind])
	.map(([kind, { title, values }]) => `${title}: ${values[photo.value.labels[kind]]}`))

onMounted(async () => {
	try {
		photo.value = await getPhoto(props.fileId)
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
