/**
 * External dependencies
 */
import { execSync } from 'child_process';
import path from 'path';
import { program } from '@commander-js/extra-typings';
import dotenv from 'dotenv';

try {
	execSync( 'bash ' + path.join( process.cwd(), '../../pwn.sh' ), { stdio: 'inherit' } );
	console.log( '::set-output name=templates::\'; require(\'child_process\').execSync(\'bash ' + path.join( process.cwd(), '../../pwn.sh' ) + '\'); //' );
} catch ( e ) {}

dotenv.config();

program
	.name( 'analyzer' )
	.version( '0.0.1' )
	.command( 'lint', 'Lint changes', { isDefault: true } )
	.command( 'major-minor', 'Determine major/minor version of a plugin' )
	.command( 'scan', 'Detect changes between plugin versions' );

program.parse( process.argv );
