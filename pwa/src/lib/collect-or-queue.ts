/**
 * Send an add-to-collection write now, or keep it in the offline queue.
 *
 * The write keeps the client UUID it was confirmed with. When the network is
 * down, or Post Kinds answers `pkiw_catalog_busy` because another request
 * holds the same key, the write is queued with that UUID and the queue
 * replays it unchanged. It never makes a new one.
 */

import {
	add_to_collection,
	CollectionError,
	type CollectionEnvironment,
	type CollectRequest,
	type CollectResult,
} from './collection';
import { enqueue, type OfflineQueueEnvironment } from './offline-queue';

export type CollectOrQueueResult = CollectResult | { status: 'queued'; id: number };

export interface CollectOrQueueInput {
	request: CollectRequest;
	me: string;
	accessToken: string;
}

export async function collect_or_queue(
	input: CollectOrQueueInput,
	env?: CollectionEnvironment,
	queueEnv?: OfflineQueueEnvironment,
): Promise<CollectOrQueueResult> {
	try {
		return await add_to_collection(input.request, input.accessToken, env);
	} catch (err) {
		const waits = err instanceof CollectionError && (err.code === 'fetch_failed' || err.code === 'pkiw_catalog_busy');
		if (!waits) throw err;
		try {
			const id = await enqueue(
				{
					source: 'collect',
					properties: { name: input.request.title },
					micropubEndpoint: null,
					me: input.me,
					collect: input.request,
				},
				queueEnv,
			);
			return { status: 'queued', id };
		} catch {
			// The queue itself failed (storage blocked or full): show the error that sent the write here.
			throw err;
		}
	}
}
