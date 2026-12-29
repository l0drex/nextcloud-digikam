<template>
	<section v-for="{ path, name, parent, photos } in shown" :key="path">
		<h3>
			{{ name }}
			<small v-if="parent">{{ parent }}</small>
		</h3>
		<PhotoGrid :photos="photos" @open="$emit('open', $event)" />
	</section>
	<div v-if="limit < total" ref="end" class="end">
		<NcLoadingIcon :size="32" />
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import PhotoGrid from './PhotoGrid.vue'

const PAGE = 200

const props = defineProps({
	/** Array of { path, photos }, photos as in PhotoGrid */
	folders: { type: Array, required: true },
})
defineEmits(['open'])

const end = useTemplateRef('end')
const limit = ref(PAGE)
const total = computed(() => props.folders.reduce((sum, { photos }) => sum + photos.length, 0))

/** The folders up to the limit, the last one may be cut */
const shown = computed(() => {
	const result = []
	let left = limit.value
	for (const { path, photos } of props.folders) {
		if (left <= 0) {
			break
		}
		const parts = path.split('/')
		result.push({
			path,
			name: parts.pop() || 'All files',
			parent: parts.join(' / '),
			photos: photos.slice(0, left),
		})
		left -= photos.length
	}
	return result
})

let observer
onMounted(() => {
	if (!end.value) {
		return
	}
	let scroller = end.value.parentElement
	while (scroller && !/auto|scroll/.test(getComputedStyle(scroller).overflowY)) {
		scroller = scroller.parentElement
	}
	// Loads the next images well before the end comes into view
	observer = new IntersectionObserver(([entry]) => {
		if (!entry.isIntersecting) {
			return
		}
		limit.value += PAGE
		observer.disconnect()
		// It only reports changes, so start again in case the end is still near
		requestAnimationFrame(() => end.value && observer.observe(end.value))
	}, { root: scroller, rootMargin: '1500px' })
	observer.observe(end.value)
})
onBeforeUnmount(() => observer?.disconnect())
</script>

<style scoped>
section + section {
	margin-block-start: 32px;
}

h3 {
	margin: 0 0 8px;
	overflow-wrap: anywhere;
}

small {
	margin-inline-start: 8px;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.end {
	padding: 32px;
}
</style>
