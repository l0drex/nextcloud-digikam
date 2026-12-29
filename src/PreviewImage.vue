<template>
	<img ref="image" :src="src" alt="">
</template>

<script>
import { createQueue } from './queue.js'

// Browsers often allow six connections, this leaves some for everything else
const enqueue = createQueue(4)
</script>

<script setup>
import { onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import { previewUrl } from './api.js'
import { watchVisibility } from './scroll.js'

/** Sizes that Nextcloud has. It would round others up, and has to create each size once. */
const SMALL = 256
const LARGE = 1024

const props = defineProps({ fileId: { type: Number, required: true } })

const image = useTemplateRef('image')
const src = ref(undefined)
let next = SMALL
let near = false
let cancel = null
let unwatch = null

/** Images in view go first, from top to bottom, then the closest ones */
function priority() {
	const { top, bottom } = image.value.getBoundingClientRect()
	const distance = Math.max(-bottom, top - window.innerHeight, 0)
	return (next === LARGE ? 1e6 : 0) + (distance > 0 ? 1e5 + distance : top)
}

function load() {
	const size = next
	cancel = enqueue({
		priority,
		start(done) {
			const loader = new Image()
			loader.onload = () => {
				cancel = null
				src.value = loader.src
				// Large tiles and sharp screens need more. If the small one is not that big, there is no larger one.
				const { naturalWidth: width, naturalHeight: height } = loader
				const needed = image.value.clientWidth * window.devicePixelRatio
				const enough = size === LARGE || Math.max(width, height) < SMALL || needed <= Math.min(width, height) * 1.5
				if (enough) {
					unwatch()
				} else {
					next = LARGE
					if (near) {
						load()
					}
				}
				done()
			}
			loader.onerror = () => {
				// Tried again when it comes into view the next time
				cancel = null
				done()
			}
			loader.src = previewUrl(props.fileId, size)
			return () => {
				loader.onload = loader.onerror = null
				loader.src = ''
			}
		},
	})
}

function stop() {
	cancel?.()
	cancel = null
}

onMounted(() => {
	unwatch = watchVisibility(image.value, (isNear) => {
		near = isNear
		if (!isNear) {
			// Do not keep those in view waiting
			stop()
		} else if (!cancel) {
			load()
		}
	})
})
onBeforeUnmount(() => {
	unwatch()
	stop()
})
</script>
