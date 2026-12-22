import domReady from '@wordpress/dom-ready';
import { createRoot, useEffect, useRef } from '@wordpress/element';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { FormProvider, useForm } from 'react-hook-form';
import { Toaster } from 'react-hot-toast';
import AmazonS3 from './AmazonS3';
import CloudflareR2 from './CloudflareR2';
import { Header } from './components';
import Offload from './Offload';
import { useSaveSettings } from './utils';
import './admin.css';

// Queries run only on mount or when asked: no refetch on tab focus or reconnect, no automatic retries.
const queryClient = new QueryClient( {
	defaultOptions: {
		queries: {
			refetchOnWindowFocus: false,
			refetchOnReconnect: false,
			retry: false,
		},
	},
} );

// One shared form for all settings (the panels read/write it via
// useFormContext). Saves the whole `bilimo_settings` option shortly after
// any field goes dirty, instead of each panel calling the REST API on its own.
const SettingsForm = ( { children } ) => {
	const methods = useForm( { defaultValues: window.bilimo.settings || {} } );
	const { mutateAsync: saveSettings } = useSaveSettings();
	const values = methods.watch();
	const saveTimeoutRef = useRef( null );
	const lastSentRef = useRef( null );

	useEffect( () => {
		if ( ! methods.formState.isDirty ) {
			return;
		}

		if ( saveTimeoutRef.current ) {
			clearTimeout( saveTimeoutRef.current );
		}
		saveTimeoutRef.current = setTimeout( async () => {
			// A slow save re-renders the form before it resets: don't send the same values twice.
			const sent = JSON.stringify( values );
			if ( sent === lastSentRef.current ) {
				return;
			}
			lastSentRef.current = sent;
			try {
				const response = await saveSettings( values );
				methods.reset( response.settings );
			} catch ( _ ) {
				// Let the same values be sent again after a failed save.
				lastSentRef.current = null;
			}
		}, 800 );

		return () => clearTimeout( saveTimeoutRef.current );
	}, [ values, methods, methods.formState.isDirty, saveSettings ] );

	return <FormProvider { ...methods }>{ children }</FormProvider>;
};

// Settings panel of each built-in provider.
const providerPanels = { s3: AmazonS3, r2: CloudflareR2 };

const App = () => (
	<QueryClientProvider client={ queryClient }>
		<Toaster toastOptions={ { className: 'text-sm text-gray-600 mt-8' } } />
		<SettingsForm>
			<div className="bg-white border border-slate-200 shadow-sm rounded-2xl">
				<div className="px-6 pt-5 pb-5">
					<Header />
				</div>
			</div>
			<div className="mt-6">
				<Offload panels={ providerPanels } />
			</div>
		</SettingsForm>
	</QueryClientProvider>
);

domReady( () => {
	const rootElement = document.getElementById( 'bilimo-root' );
	if ( rootElement ) {
		const root = createRoot( rootElement );
		root.render( <App /> );
	}
} );
