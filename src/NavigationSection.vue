<template>
	<li class="section">
		<button type="button" :aria-expanded="open ? 'true' : 'false'" @click="toggle">
			<span>{{ name }}</span>
			<NcIconSvgWrapper :path="open ? mdiChevronUp : mdiChevronDown" />
		</button>
		<ul v-if="open">
			<slot />
		</ul>
	</li>
</template>

<script setup>
import { mdiChevronDown, mdiChevronUp } from '@mdi/js'
import { ref } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

const props = defineProps({
	name: { type: String, required: true },
	/** To remember whether it is open */
	id: { type: String, required: true },
})

const storageKey = `prophoto-collapsed-${props.id}`
const open = ref(localStorage.getItem(storageKey) !== 'true')

function toggle() {
	open.value = !open.value
	localStorage.setItem(storageKey, !open.value)
}
</script>

<style scoped>
.section {
	margin-block-start: 12px;
}

button {
	display: flex;
	align-items: center;
	justify-content: space-between;
	width: 100%;
	min-height: var(--default-clickable-area);
	margin: 0;
	padding: 0;
	padding-inline-start: 8px;
	border: 0;
	border-radius: var(--border-radius-element);
	background: none;
	font-weight: bold;
	text-align: start;
}

button:hover {
	background: var(--color-background-hover);
}

button:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}

button > * {
	cursor: pointer;
}
</style>
