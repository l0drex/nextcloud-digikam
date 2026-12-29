<template>
	<NcNoteCard v-if="error" type="error" :text="error" />
	<div v-if="loaded" class="contact">
		<template v-if="contact">
			<ContactPhoto :url="contact.photo" :size="44" />
			<div class="contact__name">
				<strong>{{ contact.name }}</strong>
				<span>Contact in {{ contact.bookName }}</span>
			</div>
			<NcButton :disabled="saving" @click="dialog = 'faces'">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFaceRecognition" />
				</template>
				Choose contact photo
			</NcButton>
			<NcButton variant="tertiary" :disabled="saving" @click="dialog = 'contacts'">
				Change contact
			</NcButton>
			<NcButton variant="tertiary" :disabled="saving" @click="save(() => unlinkContact(name))">
				Remove link
			</NcButton>
		</template>
		<NcButton v-else :disabled="saving" @click="dialog = 'contacts'">
			<template #icon>
				<NcIconSvgWrapper :path="mdiCardAccountDetailsOutline" />
			</template>
			Link to a contact
		</NcButton>
	</div>

	<ContactDialog v-if="dialog === 'contacts'" :name="name" @close="dialog = ''" @choose="save(() => linkContact(name, $event.book, $event.uid))" />
	<FaceDialog v-if="dialog === 'faces'" :name="name" @close="dialog = ''" @choose="save(() => chooseContactPhoto(name, $event.id))" />
</template>

<script setup>
import { mdiCardAccountDetailsOutline, mdiFaceRecognition } from '@mdi/js'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ContactDialog from './ContactDialog.vue'
import ContactPhoto from './ContactPhoto.vue'
import FaceDialog from './FaceDialog.vue'
import { chooseContactPhoto, getContact, linkContact, unlinkContact } from './api.js'

const props = defineProps({ name: { type: String, required: true } })

const contact = ref(null)
const loaded = ref(false)
const saving = ref(false)
const error = ref('')
/** Which dialog is open: contacts, faces or none */
const dialog = ref('')

async function save(action) {
	dialog.value = ''
	saving.value = true
	error.value = ''
	try {
		contact.value = await action()
		loaded.value = true
	} catch (e) {
		error.value = e.message
	} finally {
		saving.value = false
	}
}

onMounted(() => save(() => getContact(props.name)))
</script>

<style scoped>
.contact {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-block-end: 16px;
}

.contact__name {
	display: grid;
	margin-inline-end: 8px;
	overflow-wrap: anywhere;
}

.contact__name span {
	color: var(--color-text-maxcontrast);
}
</style>
