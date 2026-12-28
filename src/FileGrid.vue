<template>
	<ul v-if="files.length" class="grid">
		<li v-for="{ fileId, name, mime } in files.slice(0, limit)" :key="fileId">
			<button type="button" :title="name" @click="$emit('open', fileId)">
				<img :class="{ picture: isPicture(mime) }" :src="previewUrl(fileId, 512)" alt="" loading="lazy">
				<span>{{ name }}</span>
			</button>
		</li>
	</ul>
	<NcEmptyContent v-else name="No files">
		<template #icon>
			<NcIconSvgWrapper :path="mdiFileMultipleOutline" />
		</template>
	</NcEmptyContent>
	<NcButton v-if="files.length > limit" class="more" @click="limit += PAGE">
		Show more
	</NcButton>
</template>

<script setup>
import { mdiFileMultipleOutline } from '@mdi/js'
import { ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { previewUrl } from './api.js'

const PAGE = 300

const props = defineProps({ files: { type: Array, required: true } })
defineEmits(['open'])

const limit = ref(PAGE)
watch(() => props.files, () => { limit.value = PAGE })

const isPicture = (mime) => /^(image|video)\//.test(mime)
</script>

<style scoped>
.grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
	gap: 16px 8px;
}

button {
	display: grid;
	gap: 4px;
	width: 100%;
	height: auto;
	margin: 0;
	padding: 0;
	border: 0;
	background: none;
	font-weight: normal;
}

img {
	display: block;
	width: 100%;
	aspect-ratio: 1;
	padding: 16px;
	border-radius: var(--border-radius-large);
	background: var(--color-background-dark);
	/* Documents and file type icons are shown whole */
	object-fit: contain;
	cursor: pointer;
}

img.picture {
	padding: 0;
	object-fit: cover;
}

span {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	cursor: pointer;
}

.more {
	margin: 16px auto;
}
</style>
