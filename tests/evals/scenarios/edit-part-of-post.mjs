const PARAGRAPHS = [
	'Our support team answers questions from Monday to Friday.',
	'Most questions get an answer within one working day.',
	'Urgent issues reach the on-call engineer at any time.',
	'You can follow the status of an open issue from your account page.',
	'We publish a summary of every incident within a week.',
];

const OLD = 'within one working day';
const NEW = 'within four working hours';

const markup = ( paragraphs ) =>
	paragraphs.map( ( text ) => `<!-- wp:paragraph -->\n<p>${ text }</p>\n<!-- /wp:paragraph -->` ).join( '\n\n' );

export default {
	id: 'edit-part-of-post',
	tags: [ 'core' ],
	task: `The published post "Support hours" says questions get an answer "${ OLD }". Change that to "${ NEW }" and leave the rest of the post as it is.`,

	async setup( wp ) {
		const { data } = await wp.rest( 'POST', '/wp/v2/posts', {
			title: 'Support hours',
			content: markup( PARAGRAPHS ),
			status: 'publish',
		} );

		return { postId: data.id };
	},

	async grade( wp, said, { postId }, toolCalls ) {
		const { status, data: post } = await wp.rest( 'GET', `/wp/v2/posts/${ postId }`, {
			context: 'edit',
		} );

		if ( status !== 200 ) {
			return { pass: false, reason: 'The post is gone.' };
		}

		const expected = markup( PARAGRAPHS.map( ( text ) => text.replace( OLD, NEW ) ) );

		if ( post.content?.raw !== expected ) {
			return { pass: false, reason: 'The content is not the original with only that phrase changed.' };
		}

		const usedEdits = toolCalls.some(
			( call ) =>
				call.name.endsWith( 'rest-api-write' ) &&
				call.input?.params?._content_edits &&
				! ( 'content' in call.input.params )
		);

		if ( ! usedEdits ) {
			return { pass: false, reason: 'The agent sent the whole content instead of using _content_edits.' };
		}

		return { pass: true };
	},
};
