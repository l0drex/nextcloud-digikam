/**
 * Loads an image in the background, so that the one shown stays until then.
 *
 * @return {function()} aborts it
 */
export function loadImage(url, onLoad, onError = () => {}) {
	const loader = new Image()
	loader.onload = () => onLoad(loader)
	loader.onerror = onError
	loader.src = url
	return () => {
		loader.onload = loader.onerror = null
		loader.src = ''
	}
}
