/**
 * The redirects table: a unified paged list from GET /redirect-entries covering both
 * standalone redirect rules and legacy redirects attached to pages or posts, with source
 * tabs, modal editing, standalone-only creation, and two-step inline delete confirmation.
 */

import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	createRedirect,
	deletePostRedirect,
	deleteRedirect,
	listRedirectEntries,
	startCheckAll,
	updatePostRedirect,
	updateRedirect,
} from '../api';
import { statusLabel } from '../status-options';
import PostRedirectFormModal from './post-redirect-form-modal';
import RedirectFormModal from './redirect-form-modal';

const EMPTY_STANDALONE_ROW = { request: '', to: '', status: 301 };

function rowKey( row ) {
	return row.source === 'post'
		? `post:${ row.post_id }`
		: `standalone:${ row.request }`;
}

function postDisplayTitle( row ) {
	const title = ( row.post_title ?? '' ).trim();

	if ( title !== '' ) {
		return title;
	}

	return sprintf(
		/* translators: %d: WordPress post ID. */
		__( '(no title) #%d', 'pv-redirects' ),
		row.post_id
	);
}

/**
 * Destination cell content: absolute URLs and site paths become links (site paths
 * resolve against the current origin, which is where the admin runs); anything else
 * (e.g. a `?p=123` query) renders as code text.
 *
 * @param {Object} props
 * @param {string} props.to Destination.
 */
function Destination( { to } ) {
	const isSitePath = to.startsWith( '/' );
	const isLinkable =
		isSitePath || to.startsWith( 'http://' ) || to.startsWith( 'https://' );

	return isLinkable ? (
		<a
			href={ isSitePath ? window.location.origin + to : to }
			target="_blank"
			rel="noreferrer"
		>
			{ to }
		</a>
	) : (
		<code>{ to }</code>
	);
}

const VALIDATION_LABELS = {
	ok: __( 'Works', 'pv-redirects' ),
	broken: __( 'Broken', 'pv-redirects' ),
	unknown: __( 'Not confirmed', 'pv-redirects' ),
};

/**
 * What the opt-in destination check found, below the destination.
 *
 * @param {Object} props
 * @param {Object} props.validation Result from the REST entry.
 */
function ValidationResult( { validation } ) {
	const label = VALIDATION_LABELS[ validation.status ];
	const isBroken = validation.status === 'broken';

	return (
		<div className="description">
			{ label && (
				<strong style={ isBroken ? { color: '#b32d2e' } : undefined }>
					{ label }:{ ' ' }
				</strong>
			) }
			{ validation.message }
			{ validation.checked_at && (
				<>
					{ ' ' }
					{ sprintf(
						/* translators: %s: date of the last check. */
						__( 'Checked %s.', 'pv-redirects' ),
						new Date( validation.checked_at ).toLocaleDateString()
					) }
				</>
			) }
		</div>
	);
}

/**
 * Source cell content: "Standalone" for option-stored rules, or `<Post Type>: <Title>`
 * (linked to the WordPress editor when available) plus inactive/unpublished status labels
 * for redirects attached to pages or posts.
 *
 * @param {Object} props
 * @param {Object} props.row Redirect entry row.
 */
function SourceCell( { row } ) {
	if ( row.source !== 'post' ) {
		return __( 'Standalone', 'pv-redirects' );
	}

	const title = postDisplayTitle( row );
	const typeLabel = row.post_type_label || row.post_type || '';
	const notes = [];

	if ( ! row.active ) {
		notes.push( __( 'Inactive', 'pv-redirects' ) );
	}

	if (
		row.post_status &&
		row.post_status !== 'publish' &&
		row.post_status !== 'inherit'
	) {
		notes.push( row.post_status_label || row.post_status );
	}

	return (
		<>
			{ typeLabel !== '' && `${ typeLabel }: ` }
			{ row.edit_url ? (
				<a href={ row.edit_url } target="_blank" rel="noreferrer">
					{ title }
				</a>
			) : (
				title
			) }
			{ notes.length > 0 && ` (${ notes.join( ', ' ) })` }
		</>
	);
}

export default function RedirectsManager( { pushNotice, settingsVersion } ) {
	const [ activeSource, setActiveSource ] = useState( 'all' );
	const [ rows, setRows ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ counts, setCounts ] = useState( {
		all: 0,
		standalone: 0,
		post: 0,
	} );
	const [ checkAll, setCheckAll ] = useState( null );
	const [ isStartingCheckAll, setIsStartingCheckAll ] = useState( false );
	const [ hasLoaded, setHasLoaded ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ totalPages, setTotalPages ] = useState( 1 );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState( '' );
	const [ standaloneModalRow, setStandaloneModalRow ] = useState( null );
	const [ postModalRow, setPostModalRow ] = useState( null );
	const [ confirmingDeleteKey, setConfirmingDeleteKey ] = useState( '' );
	const [ deletingKey, setDeletingKey ] = useState( '' );
	const loadId = useRef( 0 );
	const currentView = useRef();
	currentView.current = { source: activeSource, page };

	const load = useCallback( async ( targetSource, targetPage ) => {
		const requestId = loadId.current + 1;
		loadId.current = requestId;

		setIsLoading( true );
		setLoadError( '' );

		try {
			const data = await listRedirectEntries( targetSource, targetPage );

			if ( loadId.current !== requestId ) {
				return;
			}

			const loaded = Array.isArray( data.entries ) ? data.entries : [];
			const returnedTotal = data.total ?? loaded.length;

			// Fixing the last row of the Broken tab's last page leaves that page empty.
			if ( loaded.length === 0 && targetPage > 1 && returnedTotal > 0 ) {
				await load(
					targetSource,
					Math.ceil( returnedTotal / ( data.per_page ?? 20 ) )
				);
				return;
			}

			setRows( loaded );
			setTotal( returnedTotal );
			setCounts( {
				all: data.counts?.all ?? returnedTotal,
				standalone: data.counts?.standalone ?? 0,
				post: data.counts?.post ?? 0,
				broken: data.counts?.broken,
			} );
			setCheckAll( data.check_all ?? null );
			setHasLoaded( true );
			setPage( data.page ?? targetPage );
			setTotalPages(
				Math.max(
					1,
					Math.ceil( returnedTotal / ( data.per_page ?? 20 ) )
				)
			);
		} catch ( error ) {
			if ( loadId.current !== requestId ) {
				return;
			}

			setLoadError( error.message );
		} finally {
			if ( loadId.current === requestId ) {
				setIsLoading( false );
			}
		}
	}, [] );

	useEffect( () => {
		load( currentView.current.source, currentView.current.page );
	}, [ load, settingsVersion ] );

	function handleTabSelect( tabName ) {
		if ( tabName === activeSource ) {
			return;
		}

		setActiveSource( tabName );
		setRows( [] );
		setPage( 1 );
		setConfirmingDeleteKey( '' );
		load( tabName, 1 );
	}

	/**
	 * Save the standalone redirect modal form. Editing with a changed request path is a
	 * rename: re-create under the new key first, then remove the old one, so a rule
	 * always exists.
	 *
	 * @param {Object}  row                Row from the form.
	 * @param {string}  row.request        Request path.
	 * @param {string}  row.to             Destination.
	 * @param {number}  row.status         HTTP status.
	 * @param {boolean} row.rejectExisting Reject matching existing keys.
	 */
	async function handleStandaloneSave( {
		request,
		to,
		status,
		rejectExisting,
	} ) {
		const original = standaloneModalRow;

		if ( original !== null && original.request !== '' ) {
			if ( request !== original.request ) {
				await createRedirect( request, to, status, rejectExisting );
				await deleteRedirect( original.request );
			} else {
				await updateRedirect( original.request, to, status );
			}

			const savedMessage = sprintf(
				/* translators: %s: request path. */
				__( 'Redirect for %s saved.', 'pv-redirects' ),
				request
			);

			pushNotice( 'success', savedMessage );
		} else {
			await createRedirect( request, to, status, rejectExisting );

			const addedMessage =
				activeSource === 'post'
					? sprintf(
							/* translators: %s: request path. */
							__(
								'Standalone redirect for %s added. Switch to All or Standalone to view it.',
								'pv-redirects'
							),
							request
						)
					: sprintf(
							/* translators: %s: request path. */
							__( 'Redirect for %s added.', 'pv-redirects' ),
							request
						);

			pushNotice( 'success', addedMessage );
		}

		setStandaloneModalRow( null );
		await load( activeSource, page );
	}

	/**
	 * Save changes to an existing page/post-attached redirect.
	 *
	 * @param {Object}  values        Updated values.
	 * @param {string}  values.to     Destination.
	 * @param {number}  values.status HTTP status.
	 * @param {boolean} values.active Active flag.
	 */
	async function handlePostSave( { to, status, active } ) {
		const target = postModalRow;

		if ( target === null ) {
			return;
		}

		await updatePostRedirect( target.post_id, to, status, active );

		const savedMessage = sprintf(
			/* translators: %s: page or post title. */
			__( 'Redirect for "%s" saved.', 'pv-redirects' ),
			postDisplayTitle( target )
		);

		pushNotice( 'success', savedMessage );
		setPostModalRow( null );
		await load( activeSource, page );
	}

	async function handleCheckAll() {
		setIsStartingCheckAll( true );

		try {
			setCheckAll( await startCheckAll() );
		} catch ( error ) {
			pushNotice( 'error', error.message );
		} finally {
			setIsStartingCheckAll( false );
		}
	}

	async function handleDelete( row ) {
		const key = rowKey( row );
		setDeletingKey( key );

		try {
			if ( row.source === 'post' ) {
				await deletePostRedirect( row.post_id );

				const removedMessage = sprintf(
					/* translators: %s: page or post title. */
					__(
						'Redirect removed from "%s". The content itself was not deleted.',
						'pv-redirects'
					),
					postDisplayTitle( row )
				);

				pushNotice( 'success', removedMessage );
			} else {
				await deleteRedirect( row.request );

				const deletedMessage = sprintf(
					/* translators: %s: request path. */
					__( 'Redirect for %s deleted.', 'pv-redirects' ),
					row.request
				);

				pushNotice( 'success', deletedMessage );
			}

			setConfirmingDeleteKey( '' );
			// The last row of a page beyond the first leaves an empty page; step back.
			await load(
				activeSource,
				rows.length === 1 && page > 1 ? page - 1 : page
			);
		} catch ( error ) {
			pushNotice( 'error', error.message );
		} finally {
			setDeletingKey( '' );
		}
	}

	const tabs = [
		{
			name: 'all',
			title: hasLoaded
				? sprintf(
						/* translators: %d: total number of redirects. */
						__( 'All (%d)', 'pv-redirects' ),
						counts.all
					)
				: __( 'All', 'pv-redirects' ),
		},
		{
			name: 'standalone',
			title: hasLoaded
				? sprintf(
						/* translators: %d: number of standalone redirects. */
						__( 'Standalone (%d)', 'pv-redirects' ),
						counts.standalone
					)
				: __( 'Standalone', 'pv-redirects' ),
		},
		{
			name: 'post',
			title: hasLoaded
				? sprintf(
						/* translators: %d: number of redirects attached to pages or posts. */
						__( 'Pages & Posts (%d)', 'pv-redirects' ),
						counts.post
					)
				: __( 'Pages & Posts', 'pv-redirects' ),
		},
	];

	// The server counts broken redirects only while destination checks are on.
	if ( counts.broken !== undefined ) {
		tabs.push( {
			name: 'broken',
			title: sprintf(
				/* translators: %d: number of redirects with a broken destination. */
				__( 'Broken (%d)', 'pv-redirects' ),
				counts.broken
			),
		} );
	}

	const pageLabel = sprintf(
		/* translators: 1: current page, 2: total pages, 3: total redirects. */
		__( 'Page %1$d of %2$d (%3$d redirects)', 'pv-redirects' ),
		page,
		totalPages,
		total
	);

	const loadErrorMessage = sprintf(
		/* translators: %s: error message. */
		__( 'Redirects could not be loaded: %s', 'pv-redirects' ),
		loadError
	);

	function emptyMessage( tabName ) {
		if ( tabName === 'post' ) {
			return __(
				'No redirects are attached to pages or posts.',
				'pv-redirects'
			);
		}

		if ( tabName === 'standalone' ) {
			return __(
				'No standalone redirects yet. Add one above.',
				'pv-redirects'
			);
		}

		if ( tabName === 'broken' ) {
			return __( 'No broken destinations found.', 'pv-redirects' );
		}

		return __( 'No redirects yet. Add one above.', 'pv-redirects' );
	}

	return (
		<>
			<h2>{ __( 'Redirects', 'pv-redirects' ) }</h2>
			<p>
				<Button
					variant="primary"
					onClick={ () =>
						setStandaloneModalRow( EMPTY_STANDALONE_ROW )
					}
				>
					{ __( 'Add Redirect', 'pv-redirects' ) }
				</Button>
			</p>
			<TabPanel
				tabs={ tabs }
				initialTabName="all"
				selectOnMove={ false }
				onSelect={ handleTabSelect }
			>
				{ ( tab ) => (
					<>
						{ tab.name === 'post' && (
							<p className="description">
								{ __(
									'Legacy redirects attached to pages or posts. Edit or remove them here — new redirects should be created with Add Redirect above.',
									'pv-redirects'
								) }
							</p>
						) }
						{ tab.name === 'broken' && checkAll !== null && (
							<p>
								<Button
									variant="secondary"
									isBusy={ isStartingCheckAll }
									disabled={
										isStartingCheckAll ||
										checkAll.is_running
									}
									onClick={ handleCheckAll }
								>
									{ __( 'Check all', 'pv-redirects' ) }
								</Button>{ ' ' }
								<span className="description">
									{ checkAll.is_running
										? sprintf(
												/* translators: %d: number of destinations. */
												__(
													'Checking in the background. Destinations left: %d. Reload this page to see progress.',
													'pv-redirects'
												),
												checkAll.remaining
											)
										: __(
												'Checks every destination again in the background, a few every 15 minutes so that other websites do not block this one.',
												'pv-redirects'
											) }
								</span>
							</p>
						) }
						{ loadError !== '' && (
							<Notice
								status="error"
								isDismissible={ false }
								actions={ [
									{
										label: __( 'Retry', 'pv-redirects' ),
										onClick: () =>
											load( activeSource, page ),
									},
								] }
							>
								{ loadErrorMessage }
							</Notice>
						) }
						{ isLoading && <Spinner /> }
						{ ! isLoading &&
							( loadError === '' || rows.length > 0 ) && (
								<table className="widefat striped">
									<thead>
										<tr>
											<th>
												{ __(
													'Request',
													'pv-redirects'
												) }
											</th>
											<th>
												{ __(
													'Destination',
													'pv-redirects'
												) }
											</th>
											<th>
												{ __(
													'Status',
													'pv-redirects'
												) }
											</th>
											<th>
												{ __(
													'Source',
													'pv-redirects'
												) }
											</th>
											<th>
												{ __(
													'Actions',
													'pv-redirects'
												) }
											</th>
										</tr>
									</thead>
									<tbody>
										{ rows.length === 0 ? (
											<tr>
												<td colSpan={ 5 }>
													{ emptyMessage( tab.name ) }
												</td>
											</tr>
										) : (
											rows.map( ( row ) => {
												const key = rowKey( row );
												const isPost =
													row.source === 'post';

												return (
													<tr key={ key }>
														<td>
															{ row.request ? (
																<code>
																	{
																		row.request
																	}
																</code>
															) : (
																'—'
															) }
														</td>
														<td>
															<Destination
																to={ row.to }
															/>
															{ row.validation && (
																<ValidationResult
																	validation={
																		row.validation
																	}
																/>
															) }
														</td>
														<td>
															{ statusLabel(
																row.status
															) }
														</td>
														<td>
															<SourceCell
																row={ row }
															/>
														</td>
														<td>
															{ confirmingDeleteKey ===
															key ? (
																<>
																	<Button
																		variant="primary"
																		isDestructive
																		isBusy={
																			deletingKey ===
																			key
																		}
																		disabled={
																			deletingKey !==
																			''
																		}
																		onClick={ () =>
																			handleDelete(
																				row
																			)
																		}
																	>
																		{ isPost
																			? __(
																					'Remove redirect',
																					'pv-redirects'
																				)
																			: __(
																					'Confirm delete',
																					'pv-redirects'
																				) }
																	</Button>{ ' ' }
																	<Button
																		variant="secondary"
																		disabled={
																			deletingKey !==
																			''
																		}
																		onClick={ () =>
																			setConfirmingDeleteKey(
																				''
																			)
																		}
																	>
																		{ __(
																			'Cancel',
																			'pv-redirects'
																		) }
																	</Button>
																</>
															) : (
																<>
																	<Button
																		variant="secondary"
																		size="small"
																		onClick={ () =>
																			isPost
																				? setPostModalRow(
																						row
																					)
																				: setStandaloneModalRow(
																						row
																					)
																		}
																	>
																		{ __(
																			'Edit',
																			'pv-redirects'
																		) }
																	</Button>{ ' ' }
																	<Button
																		variant="secondary"
																		isDestructive
																		size="small"
																		onClick={ () =>
																			setConfirmingDeleteKey(
																				key
																			)
																		}
																	>
																		{ __(
																			'Delete',
																			'pv-redirects'
																		) }
																	</Button>
																</>
															) }
														</td>
													</tr>
												);
											} )
										) }
									</tbody>
								</table>
							) }
						{ ! isLoading && rows.length > 0 && (
							<p>
								<Button
									variant="secondary"
									disabled={ page <= 1 }
									onClick={ () =>
										load( activeSource, page - 1 )
									}
								>
									{ __( 'Previous', 'pv-redirects' ) }
								</Button>{ ' ' }
								<span>{ pageLabel }</span>{ ' ' }
								<Button
									variant="secondary"
									disabled={ page >= totalPages }
									onClick={ () =>
										load( activeSource, page + 1 )
									}
								>
									{ __( 'Next', 'pv-redirects' ) }
								</Button>
							</p>
						) }
					</>
				) }
			</TabPanel>
			{ standaloneModalRow !== null && (
				<RedirectFormModal
					initial={ standaloneModalRow }
					onSubmit={ handleStandaloneSave }
					onClose={ () => setStandaloneModalRow( null ) }
				/>
			) }
			{ postModalRow !== null && (
				<PostRedirectFormModal
					initial={ postModalRow }
					onSubmit={ handlePostSave }
					onClose={ () => setPostModalRow( null ) }
				/>
			) }
		</>
	);
}
