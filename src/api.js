import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const request = async (method, path, options = {}) => {
	try {
		return (await axios({ method, url: generateUrl('/apps/filemetadata/api') + path, ...options })).data
	} catch (error) {
		throw new Error(error.response?.data?.message || 'The server could not complete this request.')
	}
}

export const getPeople = () => request('get', '/people')
export const getPhotosOfPerson = (name) => request('get', '/people/photos', { params: { name } })
export const getLabels = () => request('get', '/labels')
export const getPhotosWithLabel = (kind, value) => request('get', `/labels/${kind}/${value}`)
export const getTags = () => request('get', '/tags')
export const getPhotosWithTag = (path) => request('get', '/tags/photos', { params: { path } })
export const getPhoto = (fileId) => request('get', `/photos/${fileId}`)
export const getSettings = () => request('get', '/settings')
export const saveSettings = (folder, photosApp, favorites) => request('put', '/settings', { data: { folder, photosApp, favorites } })
export const startSync = () => request('post', '/sync')

export const previewUrl = (fileId, size) => generateUrl('/core/preview') + `?fileId=${fileId}&x=${size}&y=${size}&a=1`
export const fileUrl = (fileId) => generateUrl('/f/{fileId}', { fileId })
