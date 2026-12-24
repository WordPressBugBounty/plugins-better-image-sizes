jQuery(function($){
	'use strict';

	let clamp = num => Math.max( 0, Math.min( 1, num ) );
	let roundNumber = ( num, decimals = 2 ) => +( Math.round( num + 'e+' + decimals ) + 'e-' + decimals );

	// every focal point field works on its own, there can be more of them on the page
	let getWrap = el => $( el ).closest('.bis-focal-point');

	let setPoint = ( $wrap, left, top ) => {
		left = clamp( left );
		top = clamp( top );
		$wrap.data( 'left', left ).data( 'top', top );
		$wrap.find('.focal-point-handle').css({
			left: ( left * 100 ) + '%',
			top: ( top * 100 ) + '%'
		});
		$wrap.find('.focal-point-left').attr( 'data-value', roundNumber( left, 6 ) ).text( Math.round( left * 100 ) );
		$wrap.find('.focal-point-top').attr( 'data-value', roundNumber( top, 6 ) ).text( Math.round( top * 100 ) );
		$wrap.find('.focal-point-previews img').css( 'object-position', `${ left * 100 }% ${ top * 100 }%` );
	}

	let setPointFromEvent = ( $wrap, e ) => {
		let rect = $wrap.find('.focal-point-area img')[0].getBoundingClientRect();
		if( ! rect.width || ! rect.height ) return;
		setPoint( $wrap, ( e.clientX - rect.left ) / rect.width, ( e.clientY - rect.top ) / rect.height );
	}

	// arrow keys move by 1%, with Shift by 10%
	// capture phase, because older WordPress versions use arrows to switch images in the media modal
	document.addEventListener( 'keydown', function(e){
		let moves = {
			ArrowLeft: [ -1, 0 ],
			ArrowRight: [ 1, 0 ],
			ArrowUp: [ 0, -1 ],
			ArrowDown: [ 0, 1 ]
		};
		if( ! moves[ e.key ] || e.altKey || e.ctrlKey || e.metaKey || ! $( e.target ).is('.focal-point-area') ) return;
		e.preventDefault();
		e.stopPropagation();
		let $wrap = getWrap( e.target );
		let step = e.shiftKey ? 0.1 : 0.01;
		setPoint(
			$wrap,
			roundNumber( ( $wrap.data('left') || 0 ) + moves[ e.key ][0] * step, 2 ),
			roundNumber( ( $wrap.data('top') || 0 ) + moves[ e.key ][1] * step, 2 )
		);
	}, true );

	$(document)
	// pointer events work for mouse, touch and pen
	.on('pointerdown', '.focal-point-area', function(e){
		let event = e.originalEvent;
		if( event.pointerType === 'mouse' && event.button !== 0 ) return;
		e.preventDefault();
		this.focus();
		if( this.setPointerCapture ){
			this.setPointerCapture( event.pointerId );
		}
		$(this).addClass('dragging');
		setPointFromEvent( getWrap( this ), event );
	})
	.on('pointermove', '.focal-point-area', function(e){
		if( $(this).hasClass('dragging') ){
			setPointFromEvent( getWrap( this ), e.originalEvent );
		}
	})
	.on('pointerup pointercancel', '.focal-point-area', function(e){
		$(this).removeClass('dragging');
		if( this.releasePointerCapture && this.hasPointerCapture && this.hasPointerCapture( e.originalEvent.pointerId ) ){
			this.releasePointerCapture( e.originalEvent.pointerId );
		}
	})
	.on('click', '.pick-focal-point', function(e){
		e.preventDefault();
		let $wrap = getWrap( this );
		$(this).hide();
		$wrap.find('.save-focal-point').show();
		$wrap.find('.focal-point-area').show();
		$wrap.find('.focal-point-previews').css( 'display', 'grid' );

		let [ handleLeft, handleTop ] = String( $wrap.find('.focal-point-input').val() ).split(';').map( parseFloat );
		setPoint( $wrap, isNaN( handleLeft ) ? 0.5 : handleLeft, isNaN( handleTop ) ? 0.5 : handleTop );
		$wrap.find('.focal-point-area').trigger('focus');
	})
	.on('click', '.save-focal-point', function(e){
		e.preventDefault();
		let $wrap = getWrap( this );
		$(this).hide();
		$wrap.find('.pick-focal-point').show().trigger('focus');
		$wrap.find('.focal-point-area, .focal-point-previews').hide();
		let top = clamp( parseFloat( $wrap.find('.focal-point-top').attr('data-value') ) || 0 );
		let left = clamp( parseFloat( $wrap.find('.focal-point-left').attr('data-value') ) || 0 );
		$wrap.find('.focal-point-input').val( left + ';' + top ).trigger('change');
	});
});
