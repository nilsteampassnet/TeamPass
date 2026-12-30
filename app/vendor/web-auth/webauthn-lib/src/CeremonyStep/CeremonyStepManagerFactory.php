<?php

declare(strict_types=1);

namespace Webauthn\CeremonyStep;

use Closure;
use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\FullySpecified\ESP256;
use Cose\Algorithm\Signature\RSA\RS256;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\NativeClock;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticationExtensions\ExtensionOutputCheckerHandler;
use Webauthn\AuthenticationExtensions\PaymentExtensionOutputChecker;
use Webauthn\ClientDataCollector\ClientDataCollector;
use Webauthn\ClientDataCollector\ClientDataCollectorManager;
use Webauthn\ClientDataCollector\WebauthnAuthenticationCollector;
use Webauthn\Counter\CounterChecker;
use Webauthn\Counter\ThrowExceptionIfInvalid;
use Webauthn\Event\CanDispatchEvents;
use Webauthn\Event\NullEventDispatcher;
use Webauthn\MetadataService\CertificateChain\CertificateChainValidator;
use Webauthn\MetadataService\MetadataStatementRepository;
use Webauthn\MetadataService\StatusReportRepository;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\SecurePaymentConfirmation\BrowserBoundSignatureVerifier;
use Webauthn\SecurePaymentConfirmation\SpcInputValidation;
use Webauthn\SecurePaymentConfirmation\SpcVerifier;

final class CeremonyStepManagerFactory implements CanDispatchEvents
{
    private CounterChecker $counterChecker;

    private Manager $algorithmManager;

    private null|MetadataStatementRepository $metadataStatementRepository = null;

    private null|StatusReportRepository $statusReportRepository = null;

    private null|CertificateChainValidator $certificateChainValidator = null;

    private bool $requireStatement = true;

    /**
     * @var string[]
     */
    private array $enterpriseAttestationTrustAnchors = [];

    private null|TopOriginValidator $topOriginValidator = null;

    /**
     * @var string[]
     */
    private null|array $securedRelyingPartyId = null;

    /**
     * @var string[]
     */
    private null|array $allowedOrigins = null;

    private bool $allowSubdomains = false;

    private AttestationStatementSupportManager $attestationStatementSupportManager;

    private ExtensionOutputCheckerHandler $extensionOutputCheckerHandler;

    private null|ClientDataCollectorManager $clientDataCollectorManager = null;

    private EventDispatcherInterface $eventDispatcher;

    private bool $strictSpc = false;

    public function __construct()
    {
        $this->counterChecker = new ThrowExceptionIfInvalid();
        $this->algorithmManager = Manager::create()->add(ES256::create(), ESP256::create(), RS256::create());
        $this->attestationStatementSupportManager = new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport(),
        ]);
        $this->extensionOutputCheckerHandler = new ExtensionOutputCheckerHandler();
        $this->eventDispatcher = new NullEventDispatcher();
    }

    public function setCounterChecker(CounterChecker $counterChecker): void
    {
        $this->counterChecker = $counterChecker;
    }

    /**
     * The creation ceremonies built afterwards dispatch the events of {@see CheckMetadataStatement} with it.
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * @deprecated since 5.2.0 and will be removed in 6.0.0. Use setAllowedOrigins instead.
     * @param string[] $securedRelyingPartyId
     */
    public function setSecuredRelyingPartyId(array $securedRelyingPartyId): void
    {
        $this->securedRelyingPartyId = $securedRelyingPartyId;
    }

    /**
     * Without allowed origins, the ceremonies check the origin with {@see CheckOrigin}, which triggers a deprecation for
     * any origin other than an HTTPS origin on the host of the request: 6.0.0 only accepts that one in that case.
     *
     * @param string[] $allowedOrigins
     */
    public function setAllowedOrigins(array $allowedOrigins, bool $allowSubdomains = false): void
    {
        $this->allowedOrigins = $allowedOrigins;
        $this->allowSubdomains = $allowSubdomains;
    }

    /**
     * @internal Adjust the subdomain policy of an isolated factory without replacing its allowed origins.
     */
    public function setAllowSubdomains(bool $allowSubdomains): void
    {
        $this->allowSubdomains = $allowSubdomains;
    }

    public function setExtensionOutputCheckerHandler(ExtensionOutputCheckerHandler $extensionOutputCheckerHandler): void
    {
        $this->extensionOutputCheckerHandler = $extensionOutputCheckerHandler;
    }

    public function setClientDataCollectorManager(ClientDataCollectorManager $clientDataCollectorManager): void
    {
        $this->clientDataCollectorManager = $clientDataCollectorManager;
    }

    public function setAttestationStatementSupportManager(
        AttestationStatementSupportManager $attestationStatementSupportManager
    ): void {
        $this->attestationStatementSupportManager = $attestationStatementSupportManager;
    }

    public function setAlgorithmManager(Manager $algorithmManager): void
    {
        $this->algorithmManager = $algorithmManager;
    }

    /**
     * @see CheckMetadataStatement::enableMetadataStatementSupport()
     */
    public function enableMetadataStatementSupport(
        MetadataStatementRepository $metadataStatementRepository,
        StatusReportRepository $statusReportRepository,
        CertificateChainValidator $certificateChainValidator,
        bool $requireStatement = true,
    ): void {
        $this->metadataStatementRepository = $metadataStatementRepository;
        $this->statusReportRepository = $statusReportRepository;
        $this->certificateChainValidator = $certificateChainValidator;
        $this->requireStatement = $requireStatement;
    }

    /**
     * Reset Metadata Statement support back to disabled. Useful when cloning a
     * globally-configured factory to scope a single ceremony out of the
     * metadata pipeline.
     */
    public function disableMetadataStatementSupport(): void
    {
        $this->metadataStatementRepository = null;
        $this->statusReportRepository = null;
        $this->certificateChainValidator = null;
    }

    public function enableCertificateChainValidator(CertificateChainValidator $certificateChainValidator): void
    {
        $this->certificateChainValidator = $certificateChainValidator;
    }

    /**
     * @param string[] $trustAnchors
     *
     * @see CheckMetadataStatement::setEnterpriseAttestationTrustAnchors()
     */
    public function setEnterpriseAttestationTrustAnchors(array $trustAnchors): void
    {
        $this->enterpriseAttestationTrustAnchors = $trustAnchors;
    }

    public function enableTopOriginValidator(TopOriginValidator $topOriginValidator): void
    {
        $this->topOriginValidator = $topOriginValidator;
    }

    /**
     * Reset the top-origin validator back to disabled. Symmetric of
     * {@see self::enableTopOriginValidator()}, useful when cloning a
     * globally-configured factory to scope a single ceremony out of
     * cross-origin top-origin validation.
     */
    public function disableTopOriginValidator(): void
    {
        $this->topOriginValidator = null;
    }

    /**
     * Create an isolated SPC verifier using the current ceremony configuration.
     * Custom counter checkers used here must redact credential identifiers, counters and proof data from their logs.
     */
    public function spcVerifier(?ClockInterface $clock = null): SpcVerifier
    {
        return new SpcVerifier(clone $this, $this->eventDispatcher, $clock ?? new NativeClock());
    }

    /**
     * @internal Build the per-call ceremony after the SPC verifier has checked intent and context.
     * @param (Closure(): void)|null $onClientDataBindingVerified
     */
    public function spcCeremony(
        PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options,
        ?ClientDataCollector $paymentCollector = null,
        ?Closure $onClientDataBindingVerified = null,
    ): CeremonyStepManager {
        $factory = clone $this;
        $factory->strictSpc = true;
        $factory->extensionOutputCheckerHandler = clone $this->extensionOutputCheckerHandler;
        $factory->extensionOutputCheckerHandler->add(new PaymentExtensionOutputChecker());
        if ($factory->counterChecker instanceof ThrowExceptionIfInvalid) {
            // The default checker on the scoped factory must not log raw counter values.
            $factory->counterChecker = new ThrowExceptionIfInvalid();
        }
        $factory->setClientDataCollectorManager(new ClientDataCollectorManager([
            $paymentCollector ?? new WebauthnAuthenticationCollector(),
        ]));

        if ($options instanceof PublicKeyCredentialRequestOptions) {
            return $factory->requestCeremony();
        }

        return $factory->buildCreationCeremony(
            $options->mediation !== PublicKeyCredentialCreationOptions::MEDIATION_CONDITIONAL,
            null,
            false,
            $onClientDataBindingVerified,
        );
    }

    /**
     * @param null|string[] $allowedOriginsOverride Per-call override of {@see self::setAllowedOrigins()}.
     *                                              Pass `null` to fall back to whatever was set on the factory.
     */
    public function requestCeremony(
        ?array $allowedOriginsOverride = null,
        bool $allowSubdomainsOverride = false,
    ): CeremonyStepManager {
        /* @see https://www.w3.org/TR/webauthn-3/#sctn-verifying-assertion */
        return new CeremonyStepManager([
            new CheckAllowedCredentialList(),
            new CheckUserHandle(),
            new CheckClientDataCollectorType($this->clientDataCollectorManager),
            new CheckChallenge(),
            $this->buildOriginCheck($allowedOriginsOverride, $allowSubdomainsOverride),
            new CheckTopOrigin($this->topOriginValidator),
            new CheckRelyingPartyIdIdHash(allowLegacyFacets: ! $this->strictSpc),
            new CheckUserWasPresent(),
            new CheckUserVerification(),
            new CheckBackupBitsAreConsistent(),
            new CheckExtensions($this->extensionOutputCheckerHandler),
            new CheckSignature($this->algorithmManager),
            new CheckBrowserBoundSignature(new BrowserBoundSignatureVerifier($this->algorithmManager)),
            new CheckBackupEligibilityIsUnchanged(),
            new CheckCounter($this->counterChecker),
        ]);
    }

    /**
     * @param null|string[] $allowedOriginsOverride Per-call override of {@see self::setAllowedOrigins()}.
     */
    public function creationCeremony(
        ?array $allowedOriginsOverride = null,
        bool $allowSubdomainsOverride = false,
    ): CeremonyStepManager {
        return $this->buildCreationCeremony(true, $allowedOriginsOverride, $allowSubdomainsOverride);
    }

    /**
     * Create a ceremony manager for Conditional Create (auto-register)
     *
     * Use this when creating credentials with mediation: 'conditional',
     * where user presence may be false after password authentication.
     *
     * @param null|string[] $allowedOriginsOverride Per-call override of {@see self::setAllowedOrigins()}.
     *
     * @see https://github.com/w3c/webauthn/wiki/Explainer:-Conditional-Create
     * @see https://github.com/web-auth/webauthn-framework/issues/719
     */
    public function conditionalCreateCeremony(
        ?array $allowedOriginsOverride = null,
        bool $allowSubdomainsOverride = false,
    ): CeremonyStepManager {
        return $this->buildCreationCeremony(false, $allowedOriginsOverride, $allowSubdomainsOverride);
    }

    /**
     * @param null|string[] $allowedOriginsOverride
     * @param (Closure(): void)|null $onClientDataBindingVerified
     */
    private function buildCreationCeremony(
        bool $requireUserPresence,
        ?array $allowedOriginsOverride,
        bool $allowSubdomainsOverride,
        ?Closure $onClientDataBindingVerified = null,
    ): CeremonyStepManager {
        $metadataStatementChecker = new CheckMetadataStatement();
        $metadataStatementChecker->setEventDispatcher($this->eventDispatcher);
        if ($this->certificateChainValidator !== null) {
            $metadataStatementChecker->enableCertificateChainValidator($this->certificateChainValidator);
        }
        if ($this->metadataStatementRepository !== null && $this->statusReportRepository !== null && $this->certificateChainValidator !== null) {
            $metadataStatementChecker->enableMetadataStatementSupport(
                $this->metadataStatementRepository,
                $this->statusReportRepository,
                $this->certificateChainValidator,
                $this->requireStatement,
            );
        }
        $metadataStatementChecker->setEnterpriseAttestationTrustAnchors($this->enterpriseAttestationTrustAnchors);

        /* @see https://www.w3.org/TR/webauthn-3/#sctn-registering-a-new-credential */
        return new CeremonyStepManager([
            new CheckClientDataCollectorType($this->clientDataCollectorManager),
            new CheckChallenge(),
            $this->buildOriginCheck($allowedOriginsOverride, $allowSubdomainsOverride),
            new CheckTopOrigin($this->topOriginValidator),
            new CheckRelyingPartyIdIdHash(allowLegacyFacets: ! $this->strictSpc),
            new CheckUserWasPresent($requireUserPresence),
            new CheckUserVerification(
                $requireUserPresence || $this->strictSpc,
                verifyConditionalCreation: $this->strictSpc,
            ),
            new CheckBackupBitsAreConsistent(),
            new CheckAlgorithm(),
            new CheckExtensions($this->extensionOutputCheckerHandler),
            new CheckAttestationFormatIsKnownAndValid($this->attestationStatementSupportManager, $onClientDataBindingVerified),
            new CheckBrowserBoundSignature(new BrowserBoundSignatureVerifier($this->algorithmManager)),
            new CheckHasAttestedCredentialData(),
            $metadataStatementChecker,
            new CheckCredentialId(),
        ]);
    }

    /**
     * The allowed origins passed to the ceremony take precedence over those of the factory. Without any, the origin is
     * checked with {@see CheckOrigin}, which 6.0.0 replaces with {@see CheckSameOrigin}.
     *
     * @param null|string[] $allowedOriginsOverride
     */
    private function buildOriginCheck(
        ?array $allowedOriginsOverride,
        bool $allowSubdomainsOverride,
    ): CheckOrigin|CheckAllowedOrigins {
        if ($this->strictSpc) {
            // SPC supplies the effective origin policy on the per-call factory before building its ceremony.
            return new CheckAllowedOrigins(
                array_map(SpcInputValidation::allowedOrigin(...), $this->allowedOrigins ?? []),
                $this->allowSubdomains,
            );
        }

        if ($allowedOriginsOverride !== null) {
            return new CheckAllowedOrigins(
                $allowedOriginsOverride,
                $allowSubdomainsOverride,
                $this->securedRelyingPartyId ?? [],
            );
        }

        if ($this->allowedOrigins === null) {
            return new CheckOrigin($this->securedRelyingPartyId ?? []);
        }

        return new CheckAllowedOrigins(
            $this->allowedOrigins,
            $this->allowSubdomains,
            $this->securedRelyingPartyId ?? [],
        );
    }
}
