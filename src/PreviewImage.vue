<template>
	<!-- Some browsers draw a border around images that are not loaded yet -->
	<img ref="image" :src="src" :style="{ visibility: src ? undefined : 'hidden' }" alt="">
</template>

<script>
import { createQueue } from './queue.js'

// Browsers often allow six connections. Thumbnails are fast, so they do not wait for previews.
const previews = createQueue(4)
const thumbnails = createQueue(2)
</script>

<script setup>
import { onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import { iconUrl, previewUrl, thumbnailUrl } from './api.js'
import { loadImage } from './image.js'
import { watchVisibility } from './scroll.js'

/** Sizes that Nextcloud has. It would round others up, and has to create each size once. */
const SMALL = 256
const LARGE = 1024
/** Previews that exist already are faster than this, then the thumbnail is not needed */
const PATIENCE = 150
/** Images that are scrolled past quickly are not loaded */
const SETTLE = 80
/** Seconds until the next try if the server does not answer, for example during an update */
const RETRY = [3, 10, 30]

const props = defineProps({ fileId: { type: Number, required: true } })

const image = useTemplateRef('image')
const src = ref(undefined)
let next = SMALL
let near = false
let hasPreview = false
let previewFailed = false
/** null until it is known whether the photo contains one */
let hasThumbnail = null
let cancelPreview = null
let cancelThumbnail = null
let cancelIcon = null
let retries = 0
let timer
let retryTimer
let unwatch = null

/** Images in view go first, from top to bottom, then the closest ones */
function priority() {
	const { top, bottom } = image.value.getBoundingClientRect()
	const distance = Math.max(-bottom, top - window.innerHeight, 0)
	return (next === LARGE ? 1e6 : 0) + (distance > 0 ? 1e5 + distance : top)
}

function loadPreview() {
	const size = next
	cancelPreview = previews({
		priority,
		start: (done) => loadImage(previewUrl(props.fileId, size), (loaded) => {
			cancelPreview = null
			hasPreview = true
			stopThumbnail()
			src.value = loaded.src
			// Large tiles and sharp screens need more. If the small one is not that big, there is no larger one.
			const { naturalWidth: width, naturalHeight: height } = loaded
			const needed = image.value.clientWidth * window.devicePixelRatio
			if (size === LARGE || Math.max(width, height) < SMALL || needed <= Math.min(width, height) * 1.5) {
				unwatch()
			} else {
				next = LARGE
				if (near) {
					loadPreview()
				}
			}
			done()
		}, () => {
			// Tried again when it comes into view the next time
			cancelPreview = null
			previewFailed = true
			if (hasThumbnail === null && !cancelThumbnail) {
				loadThumbnail()
			}
			showIcon()
			done()
		}),
	})
}

function loadThumbnail() {
	clearTimeout(timer)
	cancelThumbnail = thumbnails({
		priority,
		start: (done) => loadImage(thumbnailUrl(props.fileId), (loaded) => {
			cancelThumbnail = null
			hasThumbnail = true
			src.value = loaded.src
			done()
		}, () => {
			cancelThumbnail = null
			hasThumbnail = false
			showIcon()
			done()
		}),
	})
}

function showIcon() {
	if (!previewFailed || hasThumbnail !== false || hasPreview || cancelIcon) {
		return
	}
	cancelIcon = loadImage(iconUrl(props.fileId), (loaded) => {
		cancelIcon = null
		src.value = loaded.src
	}, () => {
		// There is an icon for every file, so the server has a problem
		cancelIcon = null
		hasThumbnail = null
		retryTimer = setTimeout(start, 1000 * RETRY[Math.min(retries++, RETRY.length - 1)])
	})
}

function start() {
	clearTimeout(retryTimer)
	if (!cancelPreview) {
		previewFailed = false
		loadPreview()
	}
	if (hasThumbnail === null && !hasPreview && !cancelThumbnail) {
		clearTimeout(timer)
		timer = setTimeout(loadThumbnail, PATIENCE)
	}
}

function stopThumbnail() {
	clearTimeout(timer)
	cancelThumbnail?.()
	cancelThumbnail = null
}

function stop() {
	stopThumbnail()
	cancelPreview?.()
	cancelPreview = null
	cancelIcon?.()
	cancelIcon = null
	clearTimeout(retryTimer)
}

onMounted(() => {
	unwatch = watchVisibility(image.value, (isNear) => {
		near = isNear
		if (isNear) {
			clearTimeout(retryTimer)
			retryTimer = setTimeout(start, SETTLE)
		} else {
			// Do not keep those in view waiting
			stop()
		}
	})
})
onBeforeUnmount(() => {
	unwatch()
	stop()
})
</script>
