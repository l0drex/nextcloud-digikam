import assert from 'node:assert/strict'
import test from 'node:test'
import { createQueue } from '../../src/queue.js'

const tick = () => new Promise((resolve) => setTimeout(resolve))

/** Adds jobs that only end when told to, and records what happens */
function setup(limit) {
	const enqueue = createQueue(limit)
	const log = []
	const done = {}
	const add = (name, priority) => enqueue({
		priority: typeof priority === 'function' ? priority : () => priority,
		start(finish) {
			log.push(name)
			done[name] = finish
			return () => log.push(`abort ${name}`)
		},
	})
	return { add, log, done }
}

test('starts the most important jobs, up to the limit', async () => {
	const { add, log, done } = setup(2)
	add('c', 3)
	add('a', 1)
	add('b', 2)
	await tick()
	assert.deepEqual(log, ['a', 'b'])
	done.a()
	done.a()
	await tick()
	assert.deepEqual(log, ['a', 'b', 'c'])
})

test('uses the priority at the time a job can start', async () => {
	const { add, log, done } = setup(1)
	add('first', 0)
	await tick()
	let b = 1
	add('b', () => b)
	add('c', 2)
	b = 3
	done.first()
	await tick()
	assert.deepEqual(log, ['first', 'c'])
})

test('a cancelled job makes room for others', async () => {
	const { add, log, done } = setup(1)
	const cancelRunning = add('running', 0)
	await tick()
	const cancelWaiting = add('waiting', 1)
	add('last', 2)
	cancelWaiting()
	cancelRunning()
	cancelRunning()
	done.running()
	await tick()
	assert.deepEqual(log, ['running', 'abort running', 'last'])
	add('later', 3)
	await tick()
	assert.equal(log.length, 3)
})

test('cancelling a finished job does nothing', async () => {
	const { add, log, done } = setup(1)
	const cancel = add('a', 0)
	await tick()
	done.a()
	cancel()
	await tick()
	assert.deepEqual(log, ['a'])
})
