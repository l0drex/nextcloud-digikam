<template>
	<div ref="stage" class="stage">
		<div v-if="shown" class="frame" :style="{ width: `${frame.width}px`, height: `${frame.height}px` }">
			<img :src="shown.src" :alt="name">
			<template v-if="shown.fileId === fileId && !shown.icon">
				<span
					v-for="face in faces.filter(({ w }) => w > 0)"
					:key="face.id"
					class="box"
					:class="{ 'box--highlighted': face.id === highlighted }"
					:title="displayName(face.name)"
					:style="{ left: percent(face.x), top: percent(face.y), width: percent(face.w), height: percent(face.h) }">
					<span>{{ displayName(face.name) }}</span>
				</span>
			</template>
		</div>
		<NcLoadingIcon v-if="shown?.fileId !== fileId" class="loading" :size="48" />
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, shallowRef, useTemplateRef, watch } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { iconUrl, previewUrl, thumbnailUrl } from './api.js'
import { loadImage } from './image.js'
import { displayName } from './labels.js'

/** Sizes that Nextcloud has, it would round others up */
const MEDIUM = 1024
const LARGE = 4096
const ICON = 128
/** Until the next try if the server does not answer, for example during an update */
const RETRY = 5000

const props = defineProps({
	fileId: { type: Number, required: true },
	name: { type: String, required: true },
	faces: { type: Array, required: true },
	/** Id of the face to show the frame of, as if hovering over it */
	highlighted: { type: Number, default: null },
	/** Ids of the photos that are probably opened next */
	neighbors: { type: Array, required: true },
})

const stage = useTemplateRef('stage')
const size = reactive({ width: 0, height: 0 })
/** The image on screen. It stays until the next one has loaded. */
const shown = shallowRef(null)
let running = []
let retryTimer

const percent = (share) => share * 100 + '%'

/** As large as the stage allows. An own element, so that the faces are in the right place. */
const frame = computed(() => {
	if (shown.value.icon) {
		return { width: ICON, height: ICON }
	}
	const { ratio } = shown.value
	const width = Math.min(size.width, size.height * ratio)
	return { width, height: width / ratio }
})

function show(fileId, quality, loaded) {
	// A thumbnail may arrive after the preview
	if (shown.value?.fileId === fileId && shown.value.quality > quality) {
		return
	}
	shown.value = {
		fileId,
		quality,
		src: loaded.src,
		ratio: (loaded.naturalWidth || 1) / (loaded.naturalHeight || 1),
		icon: quality === 0,
	}
}

function load() {
	stop()
	const { fileId } = props
	const start = (...args) => running.push(loadImage(...args))
	start(thumbnailUrl(fileId), (loaded) => show(fileId, 1, loaded))
	start(previewUrl(fileId, MEDIUM), (loaded) => {
		show(fileId, 3, loaded)
		preload()
		// A smaller one than asked for means that there is no larger one
		const isWhole = Math.max(loaded.naturalWidth, loaded.naturalHeight) < MEDIUM
		if (!isWhole && Math.max(frame.value.width, frame.value.height) * window.devicePixelRatio > MEDIUM * 1.2) {
			start(previewUrl(fileId, LARGE), (large) => show(fileId, 4, large))
		}
	}, () => {
		// Most servers cannot show RAW files, but these often contain a large picture
		start(thumbnailUrl(fileId, true), (loaded) => {
			show(fileId, 2, loaded)
			preload()
		}, () => start(iconUrl(fileId), (loaded) => show(fileId, 0, loaded), () => {
			// There is an icon for every file, so the server has a problem
			retryTimer = setTimeout(load, RETRY)
		}))
	})
}

function preload() {
	for (const id of props.neighbors) {
		running.push(loadImage(thumbnailUrl(id), () => {}), loadImage(previewUrl(id, MEDIUM), () => {}))
	}
}

function stop() {
	clearTimeout(retryTimer)
	running.forEach((abort) => abort())
	running = []
}

let observer
onMounted(() => {
	observer = new ResizeObserver(([{ contentRect }]) => {
		size.width = contentRect.width
		size.height = contentRect.height
	})
	observer.observe(stage.value)
	size.width = stage.value.clientWidth
	size.height = stage.value.clientHeight
	load()
})
watch(() => props.fileId, load)
onBeforeUnmount(() => {
	observer.disconnect()
	stop()
})
</script>

<style scoped>
.stage {
	position: relative;
	display: grid;
	place-items: center;
	overflow: hidden;
	min-width: 0;
	min-height: 0;
}

.frame {
	position: relative;
}

img {
	display: block;
	width: 100%;
	height: 100%;
}

.loading {
	position: absolute;
	inset: 0;
	margin: auto;
}

.box {
	position: absolute;
	border: 2px solid #fff;
	border-radius: 4px;
	box-shadow: 0 0 0 1px #000;
	opacity: 0;
	transition: opacity 100ms;
}

.box:hover,
.box--highlighted {
	opacity: 1;
}

.box > span {
	position: absolute;
	top: 100%;
	inset-inline-start: 0;
	padding: 0 4px;
	background: rgb(0 0 0 / 70%);
	color: #fff;
	white-space: nowrap;
	/* Only the face itself shows the frame */
	pointer-events: none;
}
</style>
