<template>
	<div
		ref="track"
		class="track"
		:class="{ 'track--active': active }"
		role="scrollbar"
		aria-label="Date"
		aria-orientation="vertical"
		aria-valuemin="0"
		aria-valuemax="100"
		:aria-valuenow="Math.round(position * 100)"
		:aria-valuetext="dateAt(position)"
		@pointerdown.prevent="onDown"
		@pointermove="onMove"
		@pointerup="onUp"
		@pointercancel="onUp"
		@pointerleave="hovered = null"
		@wheel.prevent="$emit('wheel', $event)">
		<svg v-if="curve" class="activity" :width="CURVE_WIDTH" :height="height" aria-hidden="true">
			<path class="activity__area" :d="`${curve}H${CURVE_WIDTH}V${MARGIN}Z`" />
			<path class="activity__line" :d="curve" />
		</svg>
		<span v-for="{ year, y } in shownMarks" :key="y" class="year" :style="{ top: `${y}px` }" aria-hidden="true">{{ year }}</span>
		<span class="thumb" :style="{ top: `${toPixels(position)}px` }" />
		<span v-if="active" class="date" :style="{ top: `${toPixels(pointed)}px` }" aria-hidden="true">{{ dateAt(pointed) }}</span>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { curveOf } from './timeline.js'

/** Half of the thumb's height, it does not leave the track */
const MARGIN = 20
const YEAR_HEIGHT = 20
const CURVE_WIDTH = 40
/** How long the date stays after scrolling, in milliseconds */
const LINGER = 1000

const props = defineProps({
	/** From 0 at the start to 1 at the end */
	position: { type: Number, required: true },
	/** Returns the date at such a position as a text */
	dateAt: { type: Function, required: true },
	/** Array of { year, position } */
	marks: { type: Array, required: true },
	/** How many photos there are around even steps from the start to the end, from 0 to 1 */
	activity: { type: Array, required: true },
})
const emit = defineEmits(['scroll', 'wheel'])

const track = useTemplateRef('track')
const height = ref(0)
const dragging = ref(false)
const scrolling = ref(false)
/** Position of the mouse, null if it is somewhere else */
const hovered = ref(null)
/** From the middle of the thumb to where it was grabbed */
let grabbed = 0

const active = computed(() => dragging.value || scrolling.value || hovered.value !== null)
const pointed = computed(() => dragging.value ? props.position : hovered.value ?? props.position)

const toPixels = (position) => MARGIN + position * Math.max(0, height.value - 2 * MARGIN)
const toPosition = (y) => Math.min(1, Math.max(0, (y - MARGIN) / Math.max(1, height.value - 2 * MARGIN)))

/** Without those that would overlap */
const shownMarks = computed(() => {
	const result = []
	for (const { year, position } of props.marks) {
		const y = toPixels(position)
		if (!result.length || y - result.at(-1).y >= YEAR_HEIGHT) {
			result.push({ year, y })
		}
	}
	return result
})

const curve = computed(() => height.value > 2 * MARGIN ? curveOf(props.activity, CURVE_WIDTH, MARGIN, height.value - MARGIN) : '')

const pointerY = (event) => event.clientY - track.value.getBoundingClientRect().top

function onDown(event) {
	if (event.button !== 0) {
		return
	}
	track.value.setPointerCapture(event.pointerId)
	const distance = pointerY(event) - toPixels(props.position)
	grabbed = Math.abs(distance) <= MARGIN ? distance : 0
	dragging.value = true
	onMove(event)
}

function onMove(event) {
	if (dragging.value) {
		emit('scroll', toPosition(pointerY(event) - grabbed))
	} else if (event.pointerType === 'mouse') {
		hovered.value = toPosition(pointerY(event))
	}
}

function onUp() {
	dragging.value = false
	hovered.value = null
}

let timer
watch(() => props.position, () => {
	scrolling.value = true
	clearTimeout(timer)
	timer = setTimeout(() => { scrolling.value = false }, LINGER)
	// The mouse did not move, so show where the photos are now
	hovered.value = null
})

let observer
onMounted(() => {
	height.value = track.value.clientHeight
	observer = new ResizeObserver(() => { height.value = track.value.clientHeight })
	observer.observe(track.value)
})
onBeforeUnmount(() => {
	observer.disconnect()
	clearTimeout(timer)
})
</script>

<style scoped>
.track {
	position: absolute;
	z-index: 2;
	inset-block: 0;
	inset-inline-end: 0;
	width: 52px;
	cursor: pointer;
	touch-action: none;
	user-select: none;
}

.activity {
	position: absolute;
	inset-block-start: 0;
	inset-inline-end: 0;
	pointer-events: none;
}

.activity:dir(rtl) {
	transform: scaleX(-1);
}

.activity__area {
	fill: var(--color-primary-element);
	opacity: 0.12;
}

.activity__line {
	fill: none;
	stroke: var(--color-primary-element);
	stroke-width: 1.5;
	opacity: 0.6;
}

.thumb,
.year,
.date {
	position: absolute;
	transform: translateY(-50%);
	pointer-events: none;
}

.thumb {
	inset-inline-end: 3px;
	width: 6px;
	height: 40px;
	border-radius: 3px;
	background: var(--color-text-maxcontrast);
}

.track--active .thumb {
	background: var(--color-primary-element);
}

.year {
	inset-inline-end: 14px;
	color: var(--color-main-text);
	font-size: 12px;
	line-height: 20px;
}

.date {
	inset-inline-end: 16px;
	padding: 4px 12px;
	border-radius: var(--border-radius-large);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	box-shadow: 0 1px 4px var(--color-box-shadow);
	white-space: nowrap;
}

/* The photos need the space, so the years and the curve only show up while scrolling */
@media (max-width: 700px) {
	.track {
		width: 24px;
	}

	.track:not(.track--active) .activity,
	.track:not(.track--active) .year {
		display: none;
	}

	.year {
		padding: 0 6px;
		border-radius: var(--border-radius-small);
		background: var(--color-main-background);
	}
}
</style>
