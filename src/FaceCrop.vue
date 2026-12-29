<template>
	<span class="crop">
		<img
			:src="hasPreview ? previewUrl(face.fileId, 1024) : thumbnailUrl(face.fileId, true)"
			:style="position"
			alt=""
			loading="lazy"
			@error="hasPreview = false"
			@load="ratio = $event.target.naturalWidth / $event.target.naturalHeight">
	</span>
</template>

<script setup>
import { computed, ref } from 'vue'
import { previewUrl, thumbnailUrl } from './api.js'

const props = defineProps({ face: { type: Object, required: true } })
const ratio = ref(0)
/** RAW files often have none, but contain a picture */
const hasPreview = ref(true)

/** Shows only the face, by scaling and shifting the whole preview inside a square */
const position = computed(() => {
	if (!ratio.value) {
		return { visibility: 'hidden' }
	}
	// Tagged without a face region: show the whole photo
	const { x, y, w, h } = props.face.w > 0 ? props.face : { x: 0, y: 0, w: 1, h: 1 }
	// Side of the visible square, as a share of the image width
	const side = Math.min(Math.max(w, h / ratio.value) * 1.5, 1, 1 / ratio.value)
	const clamp = (value, max) => Math.min(Math.max(value, 0), Math.max(max, 0))
	const left = clamp(x + w / 2 - side / 2, 1 - side)
	const top = clamp((y + h / 2) / ratio.value - side / 2, 1 / ratio.value - side)
	return { width: `${100 / side}%`, left: `${-100 * left / side}%`, top: `${-100 * top / side}%` }
})
</script>

<style scoped>
.crop {
	position: relative;
	display: block;
	aspect-ratio: 1;
	overflow: hidden;
	border-radius: var(--border-radius-large);
	background: var(--color-background-dark);
}

img {
	position: absolute;
	max-width: none;
	height: auto;
}
</style>
