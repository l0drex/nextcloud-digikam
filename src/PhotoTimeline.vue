<template>
	<div ref="root" class="timeline" :style="{ height: `${layout.height}px` }">
		<section
			v-for="{ key, name, parent, photos, offset, top, height } in visible"
			:key="key"
			:style="{ top: `${top}px`, height: `${height}px` }">
			<h3 v-if="name" :title="parent ? `${parent} / ${name}` : name">
				{{ name }}
				<small v-if="parent">{{ parent }}</small>
			</h3>
			<PhotoGrid
				:photos="photos"
				:style="{ paddingBlockStart: `${offset}px`, gap: `${GAP}px`, gridTemplateColumns: `repeat(${layout.columns}, minmax(0, 1fr))` }"
				@open="$emit('open', $event)" />
		</section>
		<!-- Next to the element that scrolls, so that it stays in place -->
		<Teleport v-if="frame && range > 0" :to="frame">
			<DateScrollbar
				:position="Math.min(1, scrollTop / range)"
				:label-at="labelAt"
				:marks="marks"
				:activity="activity"
				@scroll="scroller.scrollTop = $event * range"
				@wheel="onWheel" />
		</Teleport>
	</div>
</template>

<script setup>
import { getCanonicalLocale } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef } from 'vue'
import DateScrollbar from './DateScrollbar.vue'
import PhotoGrid from './PhotoGrid.vue'
import { scrollerOf } from './scroll.js'
import { activityAt, GAP, layoutOf, photoAt, positionOf, visibleSections, yearMarks } from './timeline.js'

/** Photos this close to the view are on the page. Further than the distance at which previews start to load. */
const MARGIN = 800
/** The photos on the page only change after scrolling this far */
const STEP = 200
/** Points of the curve next to the scrollbar */
const POINTS = 64

const props = defineProps({
	/** Array of { key, name, parent, photos }, photos as in PhotoGrid but with their date */
	sections: { type: Array, required: true },
})
defineEmits(['open'])

const root = useTemplateRef('root')
const frame = shallowRef(null)
const width = ref(0)
const scrollTop = ref(0)
const scrollHeight = ref(0)
const viewHeight = ref(0)
/** Height of what is above the photos in the same scroller */
const above = ref(0)
let scroller = null

const range = computed(() => scrollHeight.value - viewHeight.value)
const layout = computed(() => layoutOf(width.value > 0 ? props.sections : [], width.value))
const step = computed(() => Math.floor((scrollTop.value - above.value) / STEP))
const visible = computed(() => {
	const from = step.value * STEP
	return visibleSections(layout.value, from - MARGIN, from + STEP + viewHeight.value + MARGIN)
})
const marks = computed(() => yearMarks(layout.value).map(({ year, y }) => ({
	year,
	position: Math.min(1, (above.value + y) / scrollHeight.value),
})))

const activity = computed(() => activityAt(
	layout.value,
	Array.from({ length: POINTS }, (_, i) => i / (POINTS - 1) * scrollHeight.value - above.value),
))

// The date is the time on the camera's clock, see PhotoViewer
const format = new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'medium', timeZone: 'UTC' })

/** Goes from the top of the view at the start to its bottom at the end, so that the last photo can be reached */
function labelAt(position) {
	if (!layout.value.sections.length) {
		return { folder: '', date: '' }
	}
	const { section, index } = photoAt(layout.value, position * scrollHeight.value - above.value)
	const { name, photos } = layout.value.sections[section]
	return { folder: name, date: format.format(photos[index].date * 1000) }
}

function onWheel({ deltaY, deltaMode }) {
	// Pixels, lines or pages
	scroller.scrollTop += deltaY * [1, 40, viewHeight.value][deltaMode]
}

function measure() {
	above.value = root.value.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop
	scrollTop.value = scroller.scrollTop
	scrollHeight.value = scroller.scrollHeight
	viewHeight.value = scroller.clientHeight
}

async function onResize() {
	if (root.value.clientWidth !== width.value) {
		// Keep the same photos in view
		const y = scroller.scrollTop - above.value
		const photo = y > 0 && layout.value.sections.length ? photoAt(layout.value, y) : null
		width.value = root.value.clientWidth
		await nextTick()
		if (!root.value) {
			return
		}
		if (photo) {
			scroller.scrollTop = above.value + positionOf(layout.value, photo)
		}
	}
	measure()
}

let observer
onMounted(() => {
	scroller = scrollerOf(root.value)
	frame.value = scroller.parentElement
	scroller.addEventListener('scroll', measure, { passive: true })
	observer = new ResizeObserver(onResize)
	observer.observe(scroller)
	// Also changes its height when something above the photos does
	observer.observe(root.value.parentElement)
	onResize()
})
onBeforeUnmount(() => {
	observer.disconnect()
	scroller.removeEventListener('scroll', measure)
})
</script>

<style scoped>
.timeline {
	position: relative;
}

section {
	position: absolute;
	inset-inline: 0;
}

/* Together as high as HEADING in timeline.js */
h3 {
	overflow: hidden;
	height: 32px;
	margin: 0 0 8px;
	line-height: 32px;
	text-overflow: ellipsis;
	white-space: nowrap;
}

small {
	margin-inline-start: 8px;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}
</style>
