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
export const getFilesOfPerson = (name) => request('get', '/people/files', { params: { name } })
export const getLabels = () => request('get', '/labels')
export const getFilesWithLabel = (kind, value) => request('get', `/labels/${kind}/${value}`)
export const getTags = () => request('get', '/tags')
export const getFilesWithTag = (path) => request('get', '/tags/files', { params: { path } })
export const getFiles = () => request('get', '/files')
export const getFile = (fileId) => request('get', `/files/${fileId}`)
export const getSettings = () => request('get', '/settings')
export const saveSettings = (folder, photosApp, favorites) => request('put', '/settings', { data: { folder, photosApp, favorites } })
export const startSync = () => request('post', '/sync')

/** Falls back to an icon of the file type */
export const previewUrl = (fileId, size) => generateUrl('/core/preview') + `?fileId=${fileId}&x=${size}&y=${size}&a=1&mimeFallback=true`
export const fileUrl = (fileId) => generateUrl('/f/{fileId}', { fileId })
