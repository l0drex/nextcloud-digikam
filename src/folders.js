export const folderHash = (path) => '#images/' + encodeURIComponent(path)

/** The images of a folder and all folders below it */
export const foldersIn = (folders, path) => path === ''
	? folders
	: folders.filter((folder) => folder.path === path || folder.path.startsWith(path + '/'))

/**
 * @param {Array<{path: string, photos: Array}>} folders only those that contain photos
 * @return {Array<{path: string, name: string, count: number, children: Array}>} the top level folders in the
 *     order given, each with those below it. The count includes them.
 */
export function folderTree(folders) {
	const root = { count: 0, children: [] }
	const byPath = new Map()
	for (const { path, photos } of folders) {
		let parent = root
		let current = ''
		for (const name of path === '' ? [] : path.split('/')) {
			current += (current && '/') + name
			let folder = byPath.get(current)
			if (!folder) {
				folder = { path: current, name, count: 0, children: [] }
				byPath.set(current, folder)
				parent.children.push(folder)
			}
			folder.count += photos.length
			parent = folder
		}
		root.count += photos.length
	}
	// Leave out folders that contain everything, such as the photo folder itself
	let top = root
	while (top.children.length === 1 && top.children[0].children.length > 0 && !folders.some(({ path }) => path === top.children[0].path)) {
		top = top.children[0]
	}
	return top.children
}
