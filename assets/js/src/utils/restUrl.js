/**
 * Builds a REST URL from alondra.api.root, a route and query arguments.
 *
 * Under plain permalinks the root already carries `?rest_route=/`, so the route
 * goes into that parameter and the arguments follow with `&`; under pretty
 * permalinks the arguments start with `?`.
 *
 * @param {string} route Route without a leading slash, such as `wc/v2/products/tags`.
 * @param {Object} args  Query arguments; null and undefined values are skipped.
 * @return {string}
 */
export const restUrl = (route, args = {}) => {
    const root = alondra.api.root;
    const params = new URLSearchParams();
    Object.entries(args).forEach(([key, value]) => {
        if (value !== null && value !== undefined) {
            params.append(key, value);
        }
    });
    const query = params.toString();
    const plain = root.includes('rest_route=');
    const separator = plain ? '&' : '?';
    return `${root}${route}${query ? separator + query : ''}`;
};
