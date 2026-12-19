/**
 * Edit modal for an existing redirect attached to a page or post.
 *
 * Keeps the attached content and its permalink path read-only (new redirects are created
 * as standalone rules) and lets the admin update active state, destination, and status.
 */

import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { STATUS_OPTIONS } from '../status-options';
import StatusHelp from './status-help';

/**
 * @param {Object}                                                                props
 * @param {Object}                                                                props.initial  Post redirect entry to edit.
 * @param {(row: {to: string, status: number, active: boolean}) => Promise<void>} props.onSubmit Called with `{ to, status, active }`; resolves on success, rejects on failure.
 * @param {() => void}                                                            props.onClose  Close request.
 */
export default function PostRedirectFormModal( {
	initial,
	onSubmit,
	onClose,
} ) {
	const [ active, setActive ] = useState( Boolean( initial.active ) );
	const [ destination, setDestination ] = useState( initial.to ?? '' );
	const [ status, setStatus ] = useState( String( initial.status ?? 301 ) );
	const [ errors, setErrors ] = useState( [] );
	const [ submitError, setSubmitError ] = useState( '' );
	const [ isSaving, setIsSaving ] = useState( false );

	const rawTitle = ( initial.post_title ?? '' ).trim();
	const displayTitle =
		rawTitle !== ''
			? rawTitle
			: sprintf(
					/* translators: %d: WordPress post ID. */
					__( '(no title) #%d', 'pv-redirects' ),
					initial.post_id
				);
	const typeLabel = initial.post_type_label || initial.post_type || '';
	const isUnpublished =
		Boolean( initial.post_status ) &&
		initial.post_status !== 'publish' &&
		initial.post_status !== 'inherit';

	async function handleSubmit( event ) {
		event.preventDefault();

		const trimmedDestination = destination.trim();
		const found = [];

		if ( trimmedDestination === '' ) {
			found.push( __( 'The destination is required.', 'pv-redirects' ) );
		}

		setErrors( found );
		setSubmitError( '' );

		if ( found.length > 0 ) {
			return;
		}

		setIsSaving( true );

		try {
			await onSubmit( {
				to: trimmedDestination,
				status: Number( status ),
				active,
			} );
		} catch ( error ) {
			setSubmitError( error.message );
			setIsSaving( false );
		}
	}

	return (
		<Modal
			title={ __( 'Edit Redirect', 'pv-redirects' ) }
			onRequestClose={ onClose }
		>
			<form onSubmit={ handleSubmit }>
				{ errors.length > 0 && (
					<Notice status="error" isDismissible={ false }>
						{ errors.map( ( error ) => (
							<p key={ error }>{ error }</p>
						) ) }
					</Notice>
				) }
				{ submitError !== '' && (
					<Notice status="error" isDismissible={ false }>
						{ submitError }
					</Notice>
				) }
				<p>
					<strong>{ __( 'Attached to:', 'pv-redirects' ) }</strong>{ ' ' }
					{ typeLabel !== '' && `${ typeLabel }: ` }
					{ initial.edit_url ? (
						<a
							href={ initial.edit_url }
							target="_blank"
							rel="noreferrer"
						>
							{ displayTitle }
						</a>
					) : (
						displayTitle
					) }
					{ isUnpublished &&
						` (${
							initial.post_status_label || initial.post_status
						})` }
				</p>
				{ initial.request && (
					<p>
						<strong>
							{ __( 'Request path:', 'pv-redirects' ) }
						</strong>{ ' ' }
						<code>{ initial.request }</code>
					</p>
				) }
				<p className="description">
					{ __(
						"This redirect is attached to existing content, so its request path follows that item's permalink.",
						'pv-redirects'
					) }
				</p>
				<ToggleControl
					label={ __( 'Redirect active', 'pv-redirects' ) }
					help={
						active
							? __(
									'Visitors to this content are redirected.',
									'pv-redirects'
								)
							: __(
									'Inactive — this content is served normally.',
									'pv-redirects'
								)
					}
					checked={ active }
					onChange={ setActive }
				/>
				<TextControl
					label={ __( 'Destination', 'pv-redirects' ) }
					help={ __(
						'Absolute URL, a path on this site (with or without a leading /), or a numeric post ID.',
						'pv-redirects'
					) }
					value={ destination }
					onChange={ setDestination }
					__next40pxDefaultSize
				/>
				<SelectControl
					label={ __( 'Status', 'pv-redirects' ) }
					help={ __(
						'301/308 permanent; 302/307 temporary.',
						'pv-redirects'
					) }
					value={ status }
					options={ STATUS_OPTIONS }
					onChange={ setStatus }
					__next40pxDefaultSize
				/>
				<StatusHelp />
				<p>
					<Button
						variant="secondary"
						onClick={ onClose }
						disabled={ isSaving }
					>
						{ __( 'Cancel', 'pv-redirects' ) }
					</Button>{ ' ' }
					<Button
						variant="primary"
						type="submit"
						isBusy={ isSaving }
						disabled={ isSaving }
					>
						{ __( 'Save Redirect', 'pv-redirects' ) }
					</Button>
				</p>
			</form>
		</Modal>
	);
}
