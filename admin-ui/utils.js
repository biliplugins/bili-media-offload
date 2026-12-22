import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'react-hot-toast';

// Bulk tool status, shared by the settings save and the bulk tool hooks.
const OFFLOAD_STATUS_KEY = [ 'offloadStatus' ];

// Settings (single `bilimo_settings` option).
// Initial values are localized into `window.bilimo.settings`; this mutation
// persists the whole form whenever the shared form in index.js goes dirty.

export function useSaveSettings() {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: ( changes ) =>
			apiFetch( {
				path: '/bili-media-offload/v1/settings',
				method: 'POST',
				data: changes,
			} ),
		onSuccess: ( _, changes ) => {
			if ( changes?.offload_setting ) {
				queryClient.invalidateQueries( {
					queryKey: OFFLOAD_STATUS_KEY,
				} );
			}
			toast.success( __( 'Settings saved.', 'bili-media-offload' ) );
		},
		onError: () => {
			toast.error(
				__( 'Failed to save settings.', 'bili-media-offload' )
			);
		},
	} );
}

// `service` is the provider the panel shows (sent with the request, as it may not be saved yet); `name` is used in the toasts.
export function useOffloadConnection( service, name ) {
	const {
		mutate: testConnection,
		isPending: isTesting,
		isSuccess: isConnected,
		error: connectionError,
		reset: resetConnection,
	} = useMutation( {
		// Pass `{ silent: true }` to skip toasts, `{ fields }` to save connection fields first, `{ successMessage }` to replace the success toast.
		mutationFn: ( variables ) =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/test-connection',
				method: 'POST',
				data: { ...( variables?.fields ?? {} ), service },
			} ),
		onSuccess: ( _data, variables ) => {
			if ( ! variables?.silent ) {
				toast.success(
					variables?.successMessage ||
						sprintf(
							/* translators: %s: offload provider name. */
							__(
								'%s connection verified.',
								'bili-media-offload'
							),
							name
						)
				);
			}
		},
		onError: ( error, variables ) => {
			if ( ! variables?.silent ) {
				toast.error(
					error?.message ||
						sprintf(
							/* translators: %s: offload provider name. */
							__(
								'Could not connect to %s.',
								'bili-media-offload'
							),
							name
						)
				);
			}
		},
	} );

	return {
		testConnection,
		isTesting,
		isConnected,
		connectionError,
		resetConnection,
	};
}

// Offloaded items per provider (service => count), fetched only when asked (on a provider change).
export function useOffloadedCounts() {
	const { refetch } = useQuery( {
		queryKey: [ 'offloadedCounts' ],
		queryFn: () =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/counts',
				method: 'POST',
			} ),
		enabled: false,
	} );

	return async () => ( await refetch() ).data || {};
}

// A provider's bucket list + create. Fetched once when the bucket picker mounts, no polling.
export function useOffloadBuckets( service ) {
	const {
		data: buckets = [],
		isLoading: isLoadingBuckets,
		error: bucketError,
	} = useQuery( {
		queryKey: [ 'offloadBuckets', service ],
		queryFn: () =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/buckets/list',
				method: 'POST',
				data: { service },
			} ),
	} );

	const { mutate: createBucket, isPending: isCreatingBucket } = useMutation( {
		mutationFn: ( data ) =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/buckets',
				method: 'POST',
				data: { ...data, service },
			} ),
		onError: ( error ) =>
			toast.error(
				error?.message ||
					__( 'Failed to create the bucket.', 'bili-media-offload' )
			),
	} );

	return {
		buckets,
		isLoadingBuckets,
		bucketError,
		createBucket,
		isCreatingBucket,
	};
}

// Makes the selected bucket public (R2: turns on its r2.dev URL).
export function useEnablePublicAccess( service ) {
	const { mutate: enablePublicAccess, isPending: isEnabling } = useMutation( {
		mutationFn: () =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/public-access',
				method: 'POST',
				data: { service },
			} ),
		onError: ( error ) =>
			toast.error(
				error?.message ||
					__(
						'Failed to enable public access.',
						'bili-media-offload'
					)
			),
	} );

	return { enablePublicAccess, isEnabling };
}

// Runs a fresh public-access check on every page load (and whenever the bucket
// or its location changes, since both are part of the key). `location` is the
// region, or the public URL for providers that serve from one.
export function useDeliveryCheck( service, bucket, location, enabled ) {
	const {
		data: deliveryCheck,
		refetch,
		isFetching: isCheckingDelivery,
	} = useQuery( {
		queryKey: [ 'offloadDeliveryCheck', service, bucket, location ],
		queryFn: async () => {
			try {
				return await apiFetch( {
					path: '/bili-media-offload/v1/offload/delivery-check',
					method: 'POST',
					data: { service },
				} );
			} catch ( error ) {
				toast.error(
					error?.message ||
						__(
							'Could not check public delivery.',
							'bili-media-offload'
						)
				);
				throw error;
			}
		},
		enabled,
		staleTime: Infinity,
	} );

	return { deliveryCheck, checkDeliveryAgain: refetch, isCheckingDelivery };
}

// The bulk tools share one status request (`/offload/status`): `busy` plus
// `{ eligible_count, in_queue }` per tool. Each hook selects its own section, so
// all panels poll through a single network call.

// `section` is the tool: "offload", "download" or "delete".
export function useOffloadBulkJob( section, startErrorMessage ) {
	const queryClient = useQueryClient();

	const {
		data: status,
		isLoading: isLoadingStatus,
		isFetching,
		isError: hasStatusError,
		refetch,
	} = useQuery( {
		queryKey: OFFLOAD_STATUS_KEY,
		queryFn: () =>
			apiFetch( {
				path: '/bili-media-offload/v1/offload/status',
				method: 'POST',
			} ),
		select: ( data ) =>
			data
				? {
						...data[ section ],
						busy: data.busy,
						other_provider: data.other_provider,
				  }
				: data,
		refetchInterval: 10000,
	} );

	const { mutate: start, isPending: isStarting } = useMutation( {
		mutationFn: () =>
			apiFetch( {
				path: `/bili-media-offload/v1/offload/tools/${ section }/start`,
				method: 'POST',
			} ),
		// Start returns the full status, so every panel updates at once.
		onSuccess: ( data ) =>
			queryClient.setQueryData( OFFLOAD_STATUS_KEY, data ),
		onError: ( error ) =>
			toast.error( error?.message || startErrorMessage ),
	} );

	return {
		status,
		eligibleCount: status?.eligible_count ?? 0,
		isActive: ( status?.in_queue ?? 0 ) > 0,
		isBusy: Boolean( status?.busy ),
		// Items another provider holds are still being brought back.
		hasOtherProvider: Boolean( status?.other_provider ),
		isLoadingStatus,
		isFetching,
		hasStatusError,
		refetch,
		start,
		isStarting,
	};
}

export function useBulkOffload() {
	const { status, start, ...job } = useOffloadBulkJob(
		'offload',
		__( 'Failed to start bulk offload.', 'bili-media-offload' )
	);

	return {
		...job,
		offloadedCount: status?.offloaded_count ?? 0,
		totalMediaCount: status?.total_count ?? 0,
		startOffload: start,
	};
}
