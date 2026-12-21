// Resolves the AMD module names of the plugin (qtype_sandbox/...) to the ES module sources in amd/src.
import {pathToFileURL} from 'node:url';
import {existsSync} from 'node:fs';
import path from 'node:path';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../../amd/src');

export async function resolve(specifier, context, next) {
    if (specifier.startsWith('qtype_sandbox/')) {
        let file = path.join(root, specifier.slice('qtype_sandbox/'.length) + '.js');
        if (!existsSync(file) && existsSync(file + '.stub')) {
            file += '.stub';
        }
        return {url: pathToFileURL(file).href, format: 'module', shortCircuit: true};
    }
    return next(specifier, context);
}

export async function load(url, context, next) {
    if (url.startsWith('file:') && url.includes('/amd/src/')) {
        return next(url, {...context, format: 'module'});
    }
    return next(url, context);
}
