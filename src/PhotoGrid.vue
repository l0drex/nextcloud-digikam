<template>
	<ul v-if="fileIds.length" class="grid">
		<li v-for="id in fileIds" :key="id">
			<button type="button" aria-label="Open photo" @click="$emit('open', id)">
				<img :src="previewUrl(id, 512)" alt="" loading="lazy">
			</button>
		</li>
	</ul>
	<NcEmptyContent v-else name="No photos">
		<template #icon>
			<NcIconSvgWrapper :path="mdiImageOutline" />
		</template>
	</NcEmptyContent>
</template>

<script setup>
import { mdiImageOutline } from '@mdi/js'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { previewUrl } from './api.js'

defineProps({ fileIds: { type: Array, required: true } })
defineEmits(['open'])
</script>

<style scoped>
.grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
	gap: 8px;
}

button {
	display: block;
	width: 100%;
	height: auto;
	aspect-ratio: 1;
	margin: 0;
	padding: 0;
	overflow: hidden;
	border: 0;
	border-radius: var(--border-radius-large);
	background: var(--color-background-dark);
}

img {
	display: block;
	width: 100%;
	height: 100%;
	object-fit: cover;
	cursor: pointer;
}
</style>
