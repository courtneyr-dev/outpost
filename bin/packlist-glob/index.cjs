const { glob, globSync } = require( 'glob-modern' );

// npm-packlist 3 calls glob with a callback and uses .sync for plugin-zip.
module.exports = ( pattern, options, callback ) =>
	glob( pattern, options ).then(
		( files ) => callback( null, files ),
		( error ) => callback( error )
	);
module.exports.sync = globSync;
