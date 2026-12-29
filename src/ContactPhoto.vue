<template>
	<span class="photo" :style="{ width: `${size}px`, height: `${size}px` }">
		<img v-if="url && failed !== url" :src="url" alt="" loading="lazy" @error="failed = url">
		<NcIconSvgWrapper v-else :path="mdiAccountOutline" />
	</span>
</template>

<script setup>
import { mdiAccountOutline } from '@mdi/js'
import { ref } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

defineProps({
	url: { type: String, default: null },
	size: { type: Number, required: true },
})
const failed = ref(null)
</script>

<style scoped>
.photo {
	display: grid;
	flex: none;
	place-items: center;
	overflow: hidden;
	border-radius: 50%;
	background: var(--color-background-dark);
}

img {
	width: 100%;
	height: 100%;
	object-fit: cover;
}
</style>
