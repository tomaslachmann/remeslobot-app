/** Returns RFC 6901 JSON Pointers to schemas that would produce an unknown client type. */
export function findUnspecifiedSchemas(document: unknown): string[] {
  const findings: string[] = [];
  if (!isObject(document)) return findings;
  const components = document['components'];
  if (isObject(components)) {
    for (const [name, schema] of entries(components['schemas'])) {
      walkSchema(schema, ['components', 'schemas', name], findings);
    }
    for (const [name, response] of entries(components['responses'])) {
      walkContent(response, ['components', 'responses', name], findings);
    }
    for (const [name, body] of entries(components['requestBodies'])) {
      walkContent(body, ['components', 'requestBodies', name], findings);
    }
    for (const [name, parameter] of entries(components['parameters'])) {
      walkParameter(parameter, ['components', 'parameters', name], findings);
    }
  }
  for (const [path, item] of entries(document['paths'])) {
    if (!isObject(item)) continue;
    walkParameters(item['parameters'], ['paths', path, 'parameters'], findings);
    for (const [method, operation] of entries(item)) {
      if (!isObject(operation)) continue;
      const location = ['paths', path, method];
      walkParameters(operation['parameters'], [...location, 'parameters'], findings);
      walkContent(operation['requestBody'], [...location, 'requestBody'], findings);
      for (const [status, response] of entries(operation['responses'])) {
        walkContent(response, [...location, 'responses', status], findings);
      }
    }
  }
  return findings;
}

const LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'] as const;
const CHILDREN = ['items', 'additionalProperties', 'unevaluatedItems', 'unevaluatedProperties'] as const;
const NON_TYPE_CHILDREN = ['not', 'if', 'then', 'else', 'contains', 'propertyNames'] as const;
const MAPS = ['properties', 'patternProperties', '$defs'] as const;
const NON_TYPE_MAPS = ['dependentSchemas'] as const;
const TYPE_KEYS = new Set([
  '$ref', '$dynamicRef', 'type', 'enum', 'const', 'allOf', 'anyOf', 'oneOf',
  'properties', 'patternProperties', 'additionalProperties', 'items', 'prefixItems',
]);
const OBJECT_KEYS = ['properties', 'additionalProperties', 'patternProperties', 'allOf', 'anyOf', 'oneOf', '$ref', '$dynamicRef', 'const', 'enum'] as const;

function walkParameters(parameters: unknown, path: string[], findings: string[]): void {
  if (Array.isArray(parameters)) {
    parameters.forEach((parameter, i) => walkParameter(parameter, [...path, String(i)], findings));
  }
}

function walkParameter(parameter: unknown, path: string[], findings: string[]): void {
  if (!isObject(parameter)) return;
  if ('schema' in parameter) walkSchema(parameter['schema'], [...path, 'schema'], findings);
  walkContent(parameter, path, findings);
}

function walkContent(node: unknown, path: string[], findings: string[]): void {
  if (!isObject(node)) return;
  for (const [type, content] of entries(node['content'])) {
    if (isObject(content) && 'schema' in content) {
      walkSchema(content['schema'], [...path, 'content', type, 'schema'], findings);
    }
  }
}

function walkSchema(schema: unknown, path: string[], findings: string[], check = true): void {
  if (schema === true) {
    if (check) findings.push(pointer(path));
    return;
  }
  if (!isObject(schema)) return;
  const type = schema['type'];
  const openObject = (type === 'object' || (Array.isArray(type) && type.includes('object')))
    && !OBJECT_KEYS.some((key) => key in schema);
  if (check && (!Object.keys(schema).some((key) => TYPE_KEYS.has(key)) || openObject)) {
    findings.push(pointer(path));
  }
  for (const key of [...MAPS, ...NON_TYPE_MAPS]) {
    for (const [name, child] of entries(schema[key])) {
      walkSchema(child, [...path, key, name], findings, (MAPS as readonly string[]).includes(key));
    }
  }
  for (const key of LISTS) {
    const members = schema[key];
    if (Array.isArray(members)) {
      members.forEach((member, i) => walkSchema(member, [...path, key, String(i)], findings));
    }
  }
  for (const key of [...CHILDREN, ...NON_TYPE_CHILDREN]) {
    if (key in schema) {
      walkSchema(schema[key], [...path, key], findings, (CHILDREN as readonly string[]).includes(key));
    }
  }
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function entries(value: unknown): [string, unknown][] {
  return isObject(value) ? Object.entries(value) : [];
}

function pointer(segments: string[]): string {
  return '#/' + segments.map((segment) => segment.replaceAll('~', '~0').replaceAll('/', '~1')).join('/');
}
