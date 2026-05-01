import React, { ReactElement, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
	ActivityIndicator,
	Alert,
	Platform,
	Pressable,
	SafeAreaView,
	ScrollView,
	StyleSheet,
	Text,
	TextInput,
	View,
} from 'react-native';
import {
	PaymentIntent,
	Reader,
	StripeTerminalProvider,
	useStripeTerminal,
} from '@stripe/stripe-terminal-react-native';

type JsonObject = Record<string, unknown>;

type MerchantTerminalProviderProps = {
	apiBaseUrl: string;
	children: ReactElement | ReactElement[];
	connectedAccountId: string;
};

type TapToPayMerchantScreenProps = {
	apiBaseUrl: string;
	connectedAccountId: string;
	currency?: string;
	locationId: string;
	merchantDisplayName: string;
	simulated?: boolean;
};

type PaymentIntentResponse = {
	clientSecret: string;
	id: string;
};

const DEFAULT_AMOUNT_IN_CENTS = '2500';

async function postJson<TResponse>(
	apiBaseUrl: string,
	path: string,
	body: JsonObject
): Promise<TResponse> {
	const response = await fetch(`${apiBaseUrl}${path}`, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
		},
		body: JSON.stringify(body),
	});

	const payload = await response.json();

	if (!response.ok) {
		throw new Error(
			typeof payload?.message === 'string'
				? payload.message
				: `Request failed with status ${response.status}`
		);
	}

	return payload as TResponse;
}

export function MerchantTerminalProvider( {
	apiBaseUrl,
	children,
	connectedAccountId,
}: MerchantTerminalProviderProps ) {
	const tokenProvider = useCallback(async () => {
		const { secret } = await postJson<{ secret: string }>(
			apiBaseUrl,
			'/stripe-terminal/connection-token',
			{ connectedAccountId }
		);

		return secret;
	}, [ apiBaseUrl, connectedAccountId ]);

	return (
		<StripeTerminalProvider logLevel="verbose" tokenProvider={tokenProvider}>
			{children}
		</StripeTerminalProvider>
	);
}

export default function TapToPayMerchantScreen( props: TapToPayMerchantScreenProps ) {
	return (
		<MerchantTerminalProvider
			apiBaseUrl={props.apiBaseUrl}
			connectedAccountId={props.connectedAccountId}
		>
			<TapToPayMerchantSession {...props} />
		</MerchantTerminalProvider>
	);
}

function TapToPayMerchantSession( {
	apiBaseUrl,
	connectedAccountId,
	currency = 'usd',
	locationId,
	merchantDisplayName,
	simulated = false,
}: TapToPayMerchantScreenProps ) {
	const [ amount, setAmount ] = useState(DEFAULT_AMOUNT_IN_CENTS);
	const [ busy, setBusy ] = useState(false);
	const [ discoveredReaders, setDiscoveredReaders ] = useState<Reader.Type[]>([]);
	const [ lastPaymentIntentId, setLastPaymentIntentId ] = useState<string | null>(null);
	const [ statusMessage, setStatusMessage ] = useState('Initializing Stripe Terminal...');
	const isConnectingRef = useRef(false);

	const {
		cancelDiscovering,
		collectPaymentMethod,
		confirmPaymentIntent,
		connectReader,
		connectedReader,
		connectionStatus,
		discoverReaders,
		initialize,
		retrievePaymentIntent,
	} = useStripeTerminal({
		onDidChangeConnectionStatus: (status) => {
			setStatusMessage(`Reader connection status: ${status}`);
		},
		onUpdateDiscoveredReaders: (readers) => {
			setDiscoveredReaders(readers);
		},
	});

	const amountInCents = useMemo(() => {
		const parsed = Number.parseInt(amount.replace(/[^0-9]/g, ''), 10);

		return Number.isFinite(parsed) ? parsed : 0;
	}, [ amount ]);

	const canCollectPayment = Boolean(connectedReader) && amountInCents > 0 && !busy;

	useEffect(() => {
		let mounted = true;

		const initializeTerminal = async () => {
			const { error } = await initialize();

			if (!mounted) {
				return;
			}

			if (error) {
				setStatusMessage(error.message);
				return;
			}

			setStatusMessage('Stripe Terminal is ready. Start a Tap to Pay session.');
		};

		initializeTerminal();

		return () => {
			mounted = false;
			cancelDiscovering();
		};
	}, [ cancelDiscovering, initialize ]);

	const showError = useCallback((title: string, error: unknown) => {
		const message = error instanceof Error ? error.message : String(error);

		setStatusMessage(message);
		Alert.alert(title, message);
	}, []);

	const connectTapToPayReader = useCallback(
		async (reader: Reader.Type) => {
			if (isConnectingRef.current || connectedReader) {
				return;
			}

			isConnectingRef.current = true;
			setBusy(true);
			setStatusMessage('Connecting the iPhone as a Tap to Pay reader...');

			try {
				await cancelDiscovering();

				const { error } = await connectReader({
					autoReconnectOnUnexpectedDisconnect: true,
					discoveryMethod: 'tapToPay',
					locationId,
					merchantDisplayName,
					onBehalfOf: connectedAccountId,
					reader,
					tosAcceptancePermitted: true,
				});

				if (error) {
					throw new Error(error.message);
				}

				setStatusMessage('Tap to Pay is connected. You can collect a payment.');
			} catch (error) {
				showError('Unable to connect Tap to Pay', error);
			} finally {
				isConnectingRef.current = false;
				setBusy(false);
			}
		},
		[
			cancelDiscovering,
			connectReader,
			connectedAccountId,
			connectedReader,
			locationId,
			merchantDisplayName,
			showError,
		]
	);

	useEffect(() => {
		if (discoveredReaders.length > 0) {
			connectTapToPayReader(discoveredReaders[0]);
		}
	}, [ connectTapToPayReader, discoveredReaders ]);

	const startTapToPaySession = useCallback(async () => {
		if (Platform.OS !== 'ios') {
			showError('iOS required', new Error('Tap to Pay on iPhone only runs on supported iOS devices.'));
			return;
		}

		setBusy(true);
		setDiscoveredReaders([]);
		setStatusMessage('Discovering Tap to Pay reader...');

		try {
			const { error } = await discoverReaders({
				discoveryMethod: 'tapToPay',
				simulated,
			});

			if (error) {
				throw new Error(error.message);
			}
			setBusy(false);
		} catch (error) {
			showError('Unable to discover Tap to Pay', error);
			setBusy(false);
		}
	}, [ discoverReaders, showError, simulated ]);

	const createPaymentIntent = useCallback(async () => {
		return postJson<PaymentIntentResponse>(
			apiBaseUrl,
			'/stripe-terminal/payment-intents',
			{
				amount: amountInCents,
				connectedAccountId,
				currency,
				locationId,
				paymentMethodTypes: [ 'card_present' ],
			}
		);
	}, [ amountInCents, apiBaseUrl, connectedAccountId, currency, locationId ]);

	const collectPayment = useCallback(async () => {
		if (!connectedReader) {
			showError('Reader not connected', new Error('Start a Tap to Pay session before collecting payment.'));
			return;
		}

		if (amountInCents <= 0) {
			showError('Invalid amount', new Error('Enter an amount in cents greater than zero.'));
			return;
		}

		setBusy(true);
		setStatusMessage('Creating a card-present PaymentIntent...');

		try {
			const { clientSecret, id } = await createPaymentIntent();
			setLastPaymentIntentId(id);

			const retrieved = await retrievePaymentIntent(clientSecret);

			if (retrieved.error || !retrieved.paymentIntent) {
				throw new Error(retrieved.error?.message || 'Unable to retrieve PaymentIntent.');
			}

			setStatusMessage('Ask the customer to tap their card or NFC wallet.');

			const collected = await collectPaymentMethod({
				customerCancellation: 'enableIfAvailable',
				paymentIntent: retrieved.paymentIntent,
				skipTipping: false,
				tipEligibleAmount: amountInCents,
			});

			if (collected.error || !collected.paymentIntent) {
				throw new Error(collected.error?.message || 'Payment method collection failed.');
			}

			setStatusMessage('Authorizing payment with Stripe...');

			const confirmed = await confirmPaymentIntent({
				paymentIntent: collected.paymentIntent as PaymentIntent.Type,
			});

			if (confirmed.error || !confirmed.paymentIntent) {
				throw new Error(confirmed.error?.message || 'Payment authorization failed.');
			}

			setStatusMessage(
				`Payment ${confirmed.paymentIntent.status}. Capture manually on the backend if your PaymentIntent uses manual capture.`
			);
		} catch (error) {
			showError('Payment failed', error);
		} finally {
			setBusy(false);
		}
	}, [
		amountInCents,
		collectPaymentMethod,
		confirmPaymentIntent,
		connectedReader,
		createPaymentIntent,
		retrievePaymentIntent,
		showError,
	]);

	return (
		<SafeAreaView style={styles.safeArea}>
			<ScrollView contentContainerStyle={styles.container}>
				<Text style={styles.eyebrow}>Stripe Connect merchant</Text>
				<Text style={styles.title}>Tap to Pay on iPhone</Text>
				<Text style={styles.copy}>
					Onboarded and approved merchants can connect this iPhone as a Stripe
					Terminal reader, then collect in-person contactless payments. QR-based
					payment methods can be enabled by the backend when creating the
					PaymentIntent for supported countries and currencies.
				</Text>

				<View style={styles.card}>
					<Text style={styles.label}>Connected account</Text>
					<Text style={styles.value}>{connectedAccountId}</Text>

					<Text style={styles.label}>Terminal location</Text>
					<Text style={styles.value}>{locationId}</Text>

					<Text style={styles.label}>Reader status</Text>
					<Text style={styles.value}>{connectionStatus}</Text>

					<Text style={styles.label}>Amount</Text>
					<Text style={styles.amount}>${(amountInCents / 100).toFixed(2)} {currency.toUpperCase()}</Text>
					<TextInput
						inputMode="numeric"
						keyboardType="number-pad"
						onChangeText={setAmount}
						placeholder="Amount in cents"
						style={styles.input}
						value={amount}
					/>
				</View>

				<View style={styles.row}>
					<Pressable
						accessibilityRole="button"
						disabled={busy}
						onPress={startTapToPaySession}
						style={({ pressed }) => [
							styles.button,
							pressed && styles.buttonPressed,
							busy && styles.buttonDisabled,
						]}
					>
						<Text style={styles.buttonText}>Start Tap to Pay session</Text>
					</Pressable>

					<Pressable
						accessibilityRole="button"
						disabled={!canCollectPayment}
						onPress={collectPayment}
						style={({ pressed }) => [
							styles.button,
							styles.secondaryButton,
							pressed && styles.buttonPressed,
							!canCollectPayment && styles.buttonDisabled,
						]}
					>
						<Text style={styles.buttonText}>Collect payment</Text>
					</Pressable>
				</View>

				<View style={styles.statusBox}>
					{busy ? <ActivityIndicator color="#635bff" /> : null}
					<Text style={styles.statusText}>{statusMessage}</Text>
				</View>

				<View style={styles.card}>
					<Text style={styles.label}>Discovered readers</Text>
					<Text style={styles.value}>{discoveredReaders.length}</Text>

					<Text style={styles.label}>Last PaymentIntent</Text>
					<Text style={styles.value}>{lastPaymentIntentId || 'None yet'}</Text>
				</View>
			</ScrollView>
		</SafeAreaView>
	);
}

const styles = StyleSheet.create({
	amount: {
		color: '#0a2540',
		fontSize: 28,
		fontWeight: '700',
		marginTop: 4,
	},
	button: {
		alignItems: 'center',
		backgroundColor: '#635bff',
		borderRadius: 12,
		flex: 1,
		paddingHorizontal: 16,
		paddingVertical: 14,
	},
	buttonDisabled: {
		opacity: 0.45,
	},
	buttonPressed: {
		opacity: 0.8,
	},
	buttonText: {
		color: '#ffffff',
		fontSize: 15,
		fontWeight: '700',
	},
	card: {
		backgroundColor: '#ffffff',
		borderColor: '#e6ebf1',
		borderRadius: 16,
		borderWidth: 1,
		marginTop: 20,
		padding: 18,
	},
	container: {
		padding: 20,
	},
	copy: {
		color: '#425466',
		fontSize: 16,
		lineHeight: 24,
		marginTop: 12,
	},
	eyebrow: {
		color: '#635bff',
		fontSize: 13,
		fontWeight: '700',
		letterSpacing: 0.8,
		textTransform: 'uppercase',
	},
	input: {
		backgroundColor: '#f6f9fc',
		borderColor: '#d6e0eb',
		borderRadius: 10,
		borderWidth: 1,
		color: '#0a2540',
		fontSize: 16,
		marginTop: 12,
		paddingHorizontal: 12,
		paddingVertical: 10,
	},
	label: {
		color: '#6b7c93',
		fontSize: 12,
		fontWeight: '700',
		marginTop: 14,
		textTransform: 'uppercase',
	},
	row: {
		flexDirection: 'row',
		gap: 12,
		marginTop: 20,
	},
	safeArea: {
		backgroundColor: '#f6f9fc',
		flex: 1,
	},
	secondaryButton: {
		backgroundColor: '#0a2540',
	},
	statusBox: {
		alignItems: 'center',
		backgroundColor: '#ffffff',
		borderColor: '#e6ebf1',
		borderRadius: 16,
		borderWidth: 1,
		flexDirection: 'row',
		gap: 12,
		marginTop: 20,
		padding: 18,
	},
	statusText: {
		color: '#0a2540',
		flex: 1,
		fontSize: 15,
		lineHeight: 22,
	},
	title: {
		color: '#0a2540',
		fontSize: 32,
		fontWeight: '800',
		marginTop: 8,
	},
	value: {
		color: '#0a2540',
		fontSize: 15,
		marginTop: 4,
	},
});
