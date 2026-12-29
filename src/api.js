import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const request = async (method, path, options = {}) => {
	try {
		return (await axios({ method, url: generateUrl('/apps/prophoto/api') + path, ...options })).data
	} catch (error) {
		throw new Error(error.response?.data?.message || 'The server could not complete this request.')
	}
}

export const getImages = () => request('get', '/images')
export const getPeople = () => request('get', '/people')
export const getPhotosOfPerson = (name) => request('get', '/people/photos', { params: { name } })
export const getFaces = (name) => request('get', '/people/faces', { params: { name } })
export const searchContacts = (search) => request('get', '/contacts', { params: { search } })

/** @return {object|null} the contact, with an address for its photo that avoids an old one in the browser's cache */
const contactOf = async (...args) => {
	const { contact } = await request(...args)
	return contact?.photo ? { ...contact, photo: `${contact.photo}&v=${Date.now()}` } : contact
}
export const getContact = (name) => contactOf('get', '/people/contact', { params: { name } })
export const linkContact = (name, book, uid) => contactOf('put', '/people/contact', { data: { name, book, uid } })
export const unlinkContact = (name) => contactOf('delete', '/people/contact', { params: { name } })
export const chooseContactPhoto = (name, faceId) => contactOf('put', '/people/contact/photo', { data: { name, faceId } })

export const getLabels = () => request('get', '/labels')
export const getPhotosWithLabel = (kind, value) => request('get', `/labels/${kind}/${value}`)
export const getTags = () => request('get', '/tags')
export const getPhotosWithTag = (path) => request('get', '/tags/photos', { params: { path } })
export const getPhoto = (fileId) => request('get', `/photos/${fileId}`)
export const getSettings = () => request('get', '/settings')
export const saveSettings = (folder, photosApp, favorites, contacts) => request('put', '/settings', { data: { folder, photosApp, favorites, contacts } })
export const startSync = () => request('post', '/sync')

/** Fails for files without a preview, such as RAW files on most servers */
export const previewUrl = (fileId, size) => generateUrl('/core/preview') + `?fileId=${fileId}&x=${size}&y=${size}&a=1&forceIcon=0`
/** Shows an icon for files without a preview */
export const iconUrl = (fileId) => generateUrl('/core/preview') + `?fileId=${fileId}&x=256&y=256&a=1&mimeFallback=true`
/** The picture inside the photo, which is available at once. Fails if there is none. */
export const thumbnailUrl = (fileId, large = false) => generateUrl('/apps/prophoto/api/photos/{fileId}/thumbnail', { fileId }) + (large ? '?large=1' : '')
export const fileUrl = (fileId) => generateUrl('/f/{fileId}', { fileId })
