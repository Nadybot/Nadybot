import * as JsonDecoder from "ts.data.json";

/**
 * Decode a value that can be missing or null, both become undefined
 *
 * JsonDecoder.optional() only accepts missing values, but the API of the
 * bot also sends null for them.
 */
export function optional<T>(
  decoder: JsonDecoder.Decoder<T>
): JsonDecoder.Decoder<T | undefined> {
  return JsonDecoder.optional(JsonDecoder.nullable(decoder)).map(
    (value) => value ?? undefined
  );
}

/**
 * Decode an object with arbitrary keys
 *
 * PHP serializes an empty map as [], which JsonDecoder.record() rejects.
 */
export function dictionary<T>(
  decoder: JsonDecoder.Decoder<T>
): JsonDecoder.Decoder<Record<string, T>> {
  return JsonDecoder.oneOf<Record<string, T>>([
    JsonDecoder.record(decoder),
    JsonDecoder.array(decoder).map((values) =>
      Object.fromEntries(values.entries())
    ),
  ]);
}
