<template>
	<ul v-if="photos.length" class="grid">
		<li v-for="{ id, count } in photos" :key="id">
			<button type="button" :aria-label="count > 1 ? `Open photo, ${count} files` : 'Open photo'" @click="$emit('open', id)">
				<img :src="previewUrl(id, 512)" alt="" loading="lazy">
				<span v-if="count > 1" class="count" :title="`${count} files with the same name`">
					<NcIconSvgWrapper :path="mdiImageMultipleOutline" :size="16" inline />
					{{ count }}
				</span>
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
import { mdiImageMultipleOutline, mdiImageOutline } from '@mdi/js'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { previewUrl } from './api.js'

defineProps({
	/** Array of { id, count }, count is the number of files with the same name */
	photos: { type: Array, required: true },
})
defineEmits(['open'])
</script>

<style scoped>
.grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
	gap: 8px;
}

button {
	position: relative;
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

.count {
	position: absolute;
	inset-block-start: 6px;
	inset-inline-end: 6px;
	display: flex;
	align-items: center;
	gap: 4px;
	padding: 2px 6px;
	border-radius: var(--border-radius-small);
	background: rgb(0 0 0 / 60%);
	color: #fff;
	font-size: 13px;
	pointer-events: none;
}
</style>
