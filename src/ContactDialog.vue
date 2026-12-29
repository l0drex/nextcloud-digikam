<template>
	<NcDialog :name="`Link ${name} to a contact`" size="normal" @closing="$emit('close')">
		<div class="dialog">
			<NcTextField v-model="search" label="Search contacts" type="search" />
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcLoadingIcon v-else-if="!contacts" :size="32" />
			<ul v-else-if="contacts.length">
				<li v-for="contact in contacts" :key="`${contact.book}/${contact.uid}`">
					<button type="button" @click="$emit('choose', contact)">
						<ContactPhoto :url="contact.photo" :size="36" />
						<span>{{ contact.name }}</span>
						<span class="book">{{ contact.bookName }}</span>
					</button>
				</li>
			</ul>
			<p v-else>
				No contacts found
			</p>
		</div>
	</NcDialog>
</template>

<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ContactPhoto from './ContactPhoto.vue'
import { searchContacts } from './api.js'

const props = defineProps({ name: { type: String, required: true } })
defineEmits(['choose', 'close'])

const search = ref(props.name)
const contacts = ref(null)
const error = ref('')
let timer

async function load() {
	const current = search.value
	try {
		const found = await searchContacts(current.trim())
		// Something else may have been typed in the meantime
		if (search.value === current) {
			contacts.value = found
			error.value = ''
		}
	} catch (e) {
		error.value = e.message
	}
}

watch(search, () => {
	clearTimeout(timer)
	timer = setTimeout(load, 300)
})
onBeforeUnmount(() => clearTimeout(timer))
load()
</script>

<style scoped>
.dialog {
	display: grid;
	gap: 12px;
	min-height: 240px;
	align-content: start;
	padding-block-end: 12px;
}

button {
	display: flex;
	align-items: center;
	gap: 12px;
	width: 100%;
	margin: 0;
	padding: 6px 8px;
	border: 0;
	background: none;
	font-weight: normal;
	text-align: start;
}

button:hover,
button:focus-visible {
	background: var(--color-background-hover);
}

.book {
	margin-inline-start: auto;
	color: var(--color-text-maxcontrast);
}
</style>
