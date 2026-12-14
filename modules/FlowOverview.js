// FlowOverview: apply the filter as soon as a checkbox changes.
// Without JavaScript the "Show" button does the same.
$( function () {
	$( '.flowoverview-filter .flowoverviewtoggler' ).on( 'change', function () {
		this.form.submit();
	} );
} );
