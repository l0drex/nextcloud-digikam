<template>
	<NcDialog :name="`Contact photo of ${name}`" size="large" @closing="$emit('close')">
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="!faces" :size="32" />
		<p v-else-if="!faces.length">
			This person is tagged on photos, but no face is marked on them.
		</p>
		<ul v-else class="grid">
			<li v-for="(face, index) in faces" :key="face.id">
				<button type="button" :aria-label="`Use face ${index + 1} of ${faces.length}, latest first`" @click="$emit('choose', face)">
					<FaceCrop :face="face" />
				</button>
			</li>
		</ul>
	</NcDialog>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FaceCrop from './FaceCrop.vue'
import { getFaces } from './api.js'

const props = defineProps({ name: { type: String, required: true } })
defineEmits(['choose', 'close'])

const faces = ref(null)
const error = ref('')

onMounted(async () => {
	try {
		faces.value = await getFaces(props.name)
	} catch (e) {
		error.value = e.message
	}
})
</script>

<style scoped>
.grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(110px, 1fr));
	gap: 8px;
	padding-block: 4px 12px;
}

button {
	display: block;
	width: 100%;
	height: auto;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: var(--border-radius-large);
	background: none;
	cursor: pointer;
}

button:hover,
button:focus-visible {
	outline: 3px solid var(--color-primary-element);
}
</style>
