<template>
	<li class="navigation-section">
		<button class="heading" type="button" :aria-expanded="open ? 'true' : 'false'" @click="toggle">
			<span>{{ name }}</span>
			<NcIconSvgWrapper :path="open ? mdiChevronUp : mdiChevronDown" inline />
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
/* As between other entries */
ul {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

/* More specific than Nextcloud's styles for all buttons */
.navigation-section > button.heading {
	display: flex;
	align-items: center;
	justify-content: space-between;
	width: 100%;
	min-height: 28px;
	margin: 0;
	padding: 0 8px;
	border: 0;
	border-radius: var(--border-radius-element);
	background: none;
	color: var(--color-main-text);
	font-weight: bold;
	line-height: 28px;
	text-align: start;
}

.navigation-section > button.heading:hover {
	background: var(--color-background-hover);
}

.navigation-section > button.heading:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}

.heading > * {
	cursor: pointer;
}
</style>
