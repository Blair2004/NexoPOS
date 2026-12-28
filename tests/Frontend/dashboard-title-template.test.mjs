import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compile } from '@vue/compiler-dom';

test( 'the dashboard compiler retains escaped names and interpolation braces as text', () => {
    const blade = readFileSync( new URL( '../../resources/views/common/dashboard/title.blade.php', import.meta.url ), 'utf8' );
    const headingBlock = blade.match( /<div class="min-w-0"[^>]*>[\s\S]*?<\/div>/ )[0];

    // Blade's HTTP regression separately verifies that its interpolation escapes
    // each stored value. Compile the equivalent markup as the dashboard does.
    const escaped = 'Customer &lt;b&gt;A&amp;B&lt;/b&gt; {{ 7 * 7 }}';
    const template = headingBlock.replace( /{{ \$title[^]*?}}/, escaped ).replace( /{{ \$description[^]*?}}/, escaped );
    const { code } = compile( template );

    assert.match( code, /Customer <b>A&B<\/b> {{ 7 \* 7 }}/ );
    assert.doesNotMatch( code, /_toDisplayString|createElementVNode\("b"/ );
} );
