import ExpoModulesCore
import LocalAuthentication
import Security

/**
 Nativní modul podpisu zařízení (#276). JS dostane jen veřejný klíč a podpisy; soukromý klíč
 zůstává v Secure Enclave ({@see SigningKey}). Chyby nesou stálé kódy, které čte
 `src/signature/nativeDeviceSigner.ts`.
 */
public final class DeviceSigningModule: Module {
  public func definition() -> ModuleDefinition {
    Name("DeviceSigning")

    AsyncFunction("publicKey") { () throws -> String in
      try SigningFailure.coded { try SigningKey.publicKeySpki() }
    }

    AsyncFunction("sign") { (message: String, reason: String) throws -> String in
      try SigningFailure.coded { try SigningKey.sign(message, reason: reason) }
    }
  }
}

/** Proč podpis neprošel. Kód je kontrakt s TS obalem, text je jen pro vývojáře. */
enum SigningFailure: Error {
  /** Uživatel dotaz na obličej nebo kód zrušil. */
  case cancelled
  /** Telefon klíč vytvořit neumí (bez Secure Enclave, bez kódu telefonu). */
  case unavailable
  /** Klíč v telefonu není: veřejný klíč se ještě nečetl, nebo ho systém smazal. */
  case missing
  case failed(String)

  static func from(_ error: Unmanaged<CFError>?) -> SigningFailure {
    guard let error = error?.takeRetainedValue() else { return .failed("Bez popisu chyby.") }
    let code = CFErrorGetCode(error)
    let domain = CFErrorGetDomain(error) as String
    if code == Int(errSecUserCanceled) { return .cancelled }
    if domain == LAErrorDomain, [LAError.userCancel, .systemCancel, .appCancel].map(\.rawValue).contains(code) { return .cancelled }
    if domain == LAErrorDomain, [LAError.passcodeNotSet, .biometryNotAvailable].map(\.rawValue).contains(code) { return .unavailable }

    return .failed("\(domain) \(code): \(CFErrorCopyDescription(error) as String)")
  }

  static func coded<T>(_ body: () throws -> T) throws -> T {
    do {
      return try body()
    } catch let failure as SigningFailure {
      throw failure.exception
    }
  }

  private var exception: Exception {
    switch self {
    case .cancelled: return Exception(name: "SigningCancelled", description: "Podpis zrušen.", code: "ERR_SIGNING_CANCELLED")
    case .unavailable: return Exception(name: "SigningUnavailable", description: "Telefon podpis neumí.", code: "ERR_SIGNING_UNAVAILABLE")
    case .missing: return Exception(name: "SigningKeyMissing", description: "Podpisový klíč v telefonu není.", code: "ERR_SIGNING_KEY_MISSING")
    case .failed(let reason): return Exception(name: "SigningFailed", description: reason, code: "ERR_SIGNING_FAILED")
    }
  }
}
