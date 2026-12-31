<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\CertificationPath\Policy;

use function count;
use function in_array;
use LogicException;
use SpomkyLabs\Pki\X509\Certificate\Certificate;
use SpomkyLabs\Pki\X509\Certificate\Extension\CertificatePolicy\PolicyInformation;
use SpomkyLabs\Pki\X509\CertificationPath\Exception\PathValidationException;
use SpomkyLabs\Pki\X509\CertificationPath\PathValidation\ValidatorState;

final class PolicyTree
{
    /**
     * Maximum number of nodes the valid policy tree may hold.
     *
     * RFC 5280 places no bound on the tree, and it grows multiplicatively: a policy mapping gives a node an expected
     * policy set of the size the issuing certificate chose, and the next certificate's anyPolicy then creates one
     * child per expected policy per node. The width is multiplied at every level, so the tree is exponential in the
     * path length with a base the attacker picks. Under half a megabyte of certificate policies reached a gigabyte
     * of nodes, in a path whose every signature verifies.
     *
     * No legitimate path comes anywhere near this many nodes.
     */
    private const MAX_NODES = 5000;

    /**
     * Maximum number of steps the policy processing of a certification path may take.
     *
     * A step is a node visited while walking down the tree, an expected policy read or handed out by a policy
     * mapping, or a policy or a mapping of a certificate. MAX_NODES bounds what the tree holds, not the work done on
     * it: a level of a few thousand nodes was walked again for every policy of the next certificate, a long path of
     * self-issued certificates walked every level from the root again for every certificate, and a mapping gave each
     * of thousands of nodes its own copy of thousands of expected policies. A chain of a few tens of kilobytes, every
     * signature of which verifies, took seconds to minutes, or more memory than PHP allows by default.
     *
     * Each step now takes constant time, and the bound is a fraction of a second. Real paths take a few hundred steps;
     * a tree of the largest width MAX_NODES allows, walked by a certificate with a few hundred policies, takes about a
     * tenth of the bound.
     */
    private const MAX_STEPS = 262144;

    /**
     * Number of nodes currently in the tree.
     */
    private int $nodeCount;

    /**
     * Number of steps the policy processing of the path has taken so far.
     */
    private int $steps = 0;

    /**
     * @param PolicyNode $root Initial root node
     */
    private function __construct(
        private ?PolicyNode $root
    ) {
        $this->nodeCount = $root?->nodeCount() ?? 0;
    }

    public static function create(?PolicyNode $root): self
    {
        return new self($root);
    }

    /**
     * Process policy information from the certificate.
     *
     * Certificate policies extension must be present.
     */
    public function processPolicies(ValidatorState $state, Certificate $cert): ValidatorState
    {
        $policies = $cert->tbsCertificate()
            ->extensions()
            ->certificatePolicies();
        $tree = clone $this;
        // the nodes of depth i-1 stay the same while the policies of the certificate are processed, so they are
        // gathered and indexed once rather than once per policy
        $parents = $tree->walkNodesAtDepth($state->index() - 1);
        $expecting = $tree->indexByExpectedPolicy($parents);
        $anyPolicyParents = array_values(array_filter($parents, static fn (PolicyNode $node) => $node->isAnyPolicy()));
        // (d.1) for each policy P not equal to anyPolicy
        foreach ($policies as $policy) {
            /** @var PolicyInformation $policy */
            $tree->step(1);
            if ($policy->isAnyPolicy()) {
                $tree->processAnyPolicy($policy, $cert, $state, $parents);
            } else {
                $tree->processPolicy($policy, $expecting, $anyPolicyParents);
            }
        }
        // if whole tree is pruned
        if ($tree->pruneTree($state->index() - 1) === 0) {
            return $state->withoutValidPolicyTree();
        }
        return $state->withValidPolicyTree($tree);
    }

    /**
     * Process policy mappings from the certificate.
     *
     * The mappings are applied while policy_mapping is above 0, and the nodes of the mapped policies are deleted once
     * it has reached 0. A negative inhibitPolicyMapping sets policy_mapping below 0, and such a value counts as 0, as
     * it already does for explicit_policy and inhibit_anyPolicy.
     */
    public function processMappings(ValidatorState $state, Certificate $cert): ValidatorState
    {
        $tree = clone $this;
        if ($state->policyMapping() > 0) {
            $tree->_applyMappings($cert, $state);
        } else {
            $tree->_deleteMappings($cert, $state);
        }
        // if whole tree is pruned
        if ($tree->root === null) {
            return $state->withoutValidPolicyTree();
        }
        return $state->withValidPolicyTree($tree);
    }

    /**
     * Calculate policy intersection as specified in Wrap-Up Procedure 6.1.5.g.
     *
     * @param array<string> $policies
     */
    public function calculateIntersection(ValidatorState $state, array $policies): ValidatorState
    {
        $tree = clone $this;
        $valid_policy_node_set = $tree->validPolicyNodeSet();
        // 2. If the valid_policy of any node in the valid_policy_node_set
        // is not in the user-initial-policy-set and is not anyPolicy,
        // delete this node and all its children.
        $valid_policy_node_set = array_filter(
            $valid_policy_node_set,
            function (PolicyNode $node) use ($policies) {
                if ($node->isAnyPolicy()) {
                    return true;
                }
                if (in_array($node->validPolicy(), $policies, true)) {
                    return true;
                }
                $node->remove();
                return false;
            }
        );
        // array of valid policy OIDs
        $valid_policy_set = array_map(static fn (PolicyNode $node) => $node->validPolicy(), $valid_policy_node_set);
        // 3. If the valid_policy_tree includes a node of depth n with
        // the valid_policy anyPolicy and the user-initial-policy-set
        // is not any-policy
        foreach ($tree->walkNodesAtDepth($state->index()) as $node) {
            if ($node->hasParent() && $node->isAnyPolicy()) {
                // a. Set P-Q to the qualifier_set in the node of depth n
                // with valid_policy anyPolicy.
                $pq = $node->qualifiers();
                // b. For each P-OID in the user-initial-policy-set that is not
                // the valid_policy of a node in the valid_policy_node_set,
                // create a child node whose parent is the node of depth n-1
                // with the valid_policy anyPolicy.
                $poids = array_diff($policies, $valid_policy_set);
                foreach ($tree->walkNodesAtDepth($state->index() - 1) as $parent) {
                    if ($parent->isAnyPolicy()) {
                        // Set the values in the child node as follows:
                        // set the valid_policy to P-OID, set the qualifier_set
                        // to P-Q, and set the expected_policy_set to {P-OID}.
                        foreach ($poids as $poid) {
                            $tree->addNode($parent, PolicyNode::create($poid, $pq, [$poid]));
                        }
                        break;
                    }
                }
                // c. Delete the node of depth n with the
                // valid_policy anyPolicy.
                $node->remove();
            }
        }
        // 4. If there is a node in the valid_policy_tree of depth n-1 or less
        // without any child nodes, delete that node. Repeat this step until
        // there are no nodes of depth n-1 or less without children.
        if ($tree->pruneTree($state->index() - 1) === 0) {
            return $state->withoutValidPolicyTree();
        }
        return $state->withValidPolicyTree($tree);
    }

    /**
     * Get policies at given policy tree depth.
     *
     * @param int $i Depth in range 1..n
     *
     * @return PolicyInformation[]
     */
    public function policiesAtDepth(int $i): array
    {
        $policies = [];
        foreach ($this->nodesAtDepth($i) as $node) {
            $policies[] = PolicyInformation::create($node->validPolicy(), ...$node->qualifiers());
        }
        return $policies;
    }

    /**
     * Get the valid policies in the policy domain of the trust anchor.
     *
     * These are the nodes whose parent has the valid_policy anyPolicy, the valid_policy_node_set against which RFC
     * 5280 section 6.1.5 (g)(iii) matches the user-initial-policy-set: no policy mapping applies above them. Each
     * policy is listed once, and anyPolicy only when it is valid down to depth $n.
     *
     * @param int $n Depth of the end-entity certificate
     *
     * @return PolicyInformation[]
     */
    public function anchorDomainPolicies(int $n): array
    {
        $policies = [];
        $parents = $this->root !== null && $this->root->isAnyPolicy() ? [$this->root] : [];
        for ($depth = 1; $depth <= $n; ++$depth) {
            $anyPolicyNodes = [];
            foreach (self::gatherChildren($parents) as $node) {
                if ($node->isAnyPolicy() && $depth < $n) {
                    $anyPolicyNodes[] = $node;
                    continue;
                }
                $policies[$node->validPolicy()] ??= PolicyInformation::create(
                    $node->validPolicy(),
                    ...$node->qualifiers()
                );
            }
            $parents = $anyPolicyNodes;
        }
        return array_values($policies);
    }

    /**
     * Process single policy information.
     *
     * @param array<string, array<int, PolicyNode>> $expecting The nodes of depth i-1 by expected policy
     * @param PolicyNode[] $anyPolicyParents The nodes of depth i-1 with the valid_policy anyPolicy
     */
    private function processPolicy(PolicyInformation $policy, array $expecting, array $anyPolicyParents): void
    {
        $p_oid = $policy->oid();
        // (d.1.i) for each node of depth i-1 in the valid_policy_tree
        // where P-OID is in the expected_policy_set
        $matches = $expecting[$p_oid] ?? [];
        foreach ($matches as $node) {
            $this->addNode($node, PolicyNode::create($p_oid, $policy->qualifiers(), [$p_oid]));
        }
        // (d.1.ii) if there was no match in step (i)...
        if (count($matches) === 0) {
            // ...and the valid_policy_tree includes a node of depth i-1 with
            // the valid_policy anyPolicy
            foreach ($anyPolicyParents as $node) {
                $this->addNode($node, PolicyNode::create($p_oid, $policy->qualifiers(), [$p_oid]));
            }
        }
    }

    /**
     * Process anyPolicy policy information.
     *
     * @param PolicyNode[] $parents The nodes of depth i-1
     */
    private function processAnyPolicy(
        PolicyInformation $policy,
        Certificate $cert,
        ValidatorState $state,
        array $parents
    ): void {
        $i = $state->index();
        // if (a) inhibit_anyPolicy is greater than 0 or
        // (b) i<n and the certificate is self-issued
        if (! ($state->inhibitAnyPolicy() > 0 ||
            ($i < $state->pathLength() && $cert->isSelfIssued()))) {
            return;
        }
        // for each node in the valid_policy_tree of depth i-1
        foreach ($parents as $node) {
            // the valid policies of its children, read once rather than once per expected policy
            $children = [];
            foreach ($node->children() as $child) {
                $children[$child->validPolicy()] = true;
            }
            $expected = $node->expectedPolicies();
            $this->step(count($node) + count($expected));
            // for each value in the expected_policy_set
            foreach ($expected as $p_oid) {
                // that does not appear in a child node
                if (! isset($children[$p_oid])) {
                    $this->addNode($node, PolicyNode::create($p_oid, $policy->qualifiers(), [$p_oid]));
                    $children[$p_oid] = true;
                }
            }
        }
    }

    /**
     * Apply policy mappings to the policy tree.
     */
    private function _applyMappings(Certificate $cert, ValidatorState $state): void
    {
        $policy_mappings = $cert->tbsCertificate()
            ->extensions()
            ->policyMappings();
        $i = $state->index();
        // the nodes of depth i and i-1 stay the same while the mappings are applied, except for the nodes that
        // (b.1) adds, so they are gathered and indexed once rather than once per mapping
        $levels = $this->walkLevels($i);
        $nodes = $levels[$i] ?? [];
        $byValidPolicy = [];
        foreach ($nodes as $node) {
            $byValidPolicy[$node->validPolicy()][] = $node;
        }
        // (6.1.4. b.1.) a mapping that matches no node maps the node of depth i-1 with the valid_policy anyPolicy,
        // if there is a node of depth i with the valid_policy anyPolicy
        $anyPolicyParent = null;
        if (self::firstAnyPolicyNode($nodes) !== null) {
            $anyPolicyParent = self::firstAnyPolicyNode($levels[$i - 1] ?? []);
        }
        // (6.1.4. b.1.) for each node in the valid_policy_tree of depth i...
        foreach ($policy_mappings->flattenedMappings() as $idp => $sdps) {
            $this->step(1);
            // ...where ID-P is the valid_policy
            $matches = $byValidPolicy[$idp] ?? [];
            foreach ($matches as $node) {
                // set expected_policy_set to the set of subjectDomainPolicy
                // values that are specified as equivalent to ID-P by
                // the policy mappings extension
                $this->step(count($sdps));
                $node->setExpectedPolicies(...$sdps);
            }
            // if no node of depth i in the valid_policy_tree has
            // a valid_policy of ID-P...
            if (count($matches) === 0 && $anyPolicyParent !== null) {
                $this->_applyAnyPolicyMapping($cert, $anyPolicyParent, $idp, $sdps);
            }
        }
    }

    /**
     * Apply anyPolicy mapping to the policy tree as specified in 6.1.4 (b)(1).
     *
     * @param PolicyNode $parent The node of depth i-1 with the valid_policy anyPolicy
     * @param string $idp OID of the issuer domain policy
     * @param array<string> $sdps Array of subject domain policy OIDs
     */
    private function _applyAnyPolicyMapping(Certificate $cert, PolicyNode $parent, string $idp, array $sdps): void
    {
        // try to fetch qualifiers of anyPolicy certificate policy
        try {
            $qualifiers = $cert->tbsCertificate()
                ->extensions()
                ->certificatePolicies()
                ->anyPolicy()
                ->qualifiers();
        } catch (LogicException) {
            // if there's no policies or no qualifiers
            $qualifiers = [];
        }
        // then generate a child node of the node of depth i-1
        // that has a valid_policy of anyPolicy
        $this->step(count($sdps));
        $this->addNode($parent, PolicyNode::create($idp, $qualifiers, $sdps));
    }

    /**
     * Delete nodes as specified in 6.1.4 (b)(2).
     */
    private function _deleteMappings(Certificate $cert, ValidatorState $state): void
    {
        $idps = array_flip(
            $cert->tbsCertificate()
                ->extensions()
                ->policyMappings()
                ->issuerDomainPolicies()
        );
        $this->step(count($idps));
        // delete each node of depth i in the valid_policy_tree
        // where ID-P is the valid_policy
        foreach ($this->walkNodesAtDepth($state->index()) as $node) {
            if (isset($idps[$node->validPolicy()])) {
                $node->remove();
            }
        }
        $this->pruneTree($state->index() - 1);
    }

    /**
     * Prune tree starting from given depth.
     *
     * @return int The number of nodes left in a tree
     */
    private function pruneTree(int $depth): int
    {
        if ($this->root === null) {
            return 0;
        }
        // the levels are gathered in one walk, then the nodes without children are removed from the deepest level
        // up, so that a node whose children have all been removed is removed in turn
        $levels = $this->walkLevels($depth);
        for ($i = $depth; $i > 0; --$i) {
            foreach ($levels[$i] ?? [] as $node) {
                if (count($node) === 0) {
                    $node->remove();
                }
            }
        }
        // if root has no children left
        if (count($this->root) === 0) {
            $this->root = null;
            return 0;
        }
        return $this->root->nodeCount();
    }

    /**
     * Attach a node to the tree, refusing to let it grow past the bound.
     *
     * @throws PathValidationException If the tree has grown past MAX_NODES.
     */
    private function addNode(PolicyNode $parent, PolicyNode $child): void
    {
        if (++$this->nodeCount > self::MAX_NODES) {
            throw new PathValidationException('Certificate policy tree is too large.');
        }
        $parent->addChild($child);
    }

    /**
     * Count steps of the policy processing, refusing to let the path take more than the bound.
     *
     * @throws PathValidationException If the path has taken more than MAX_STEPS steps.
     */
    private function step(int $count): void
    {
        $this->steps += $count;
        if ($this->steps > self::MAX_STEPS) {
            throw new PathValidationException('Processing the certificate policies of the path takes too many steps.');
        }
    }

    /**
     * Get all nodes at given depth.
     *
     * @return list<PolicyNode>
     */
    private function nodesAtDepth(int $i): array
    {
        return $this->levels($i)[max(0, $i)] ?? [];
    }

    /**
     * Get all nodes at given depth, counting the nodes visited on the way as steps.
     *
     * @return list<PolicyNode>
     */
    private function walkNodesAtDepth(int $i): array
    {
        return $this->walkLevels($i)[max(0, $i)] ?? [];
    }

    /**
     * Get the nodes of each depth from the root down to the given one, counting them as steps.
     *
     * @return list<list<PolicyNode>>
     */
    private function walkLevels(int $depth): array
    {
        $levels = $this->levels($depth);
        foreach ($levels as $nodes) {
            $this->step(count($nodes));
        }
        return $levels;
    }

    /**
     * Get the nodes of each depth from the root down to the given one, in a single walk down the tree.
     *
     * @return list<list<PolicyNode>> The nodes of depth 0 to $depth, fewer when the tree is not as deep
     */
    private function levels(int $depth): array
    {
        if ($this->root === null) {
            return [];
        }
        $levels = [[$this->root]];
        for ($i = 1; $i <= $depth; ++$i) {
            $nodes = self::gatherChildren($levels[$i - 1]);
            if (count($nodes) === 0) {
                break;
            }
            $levels[] = $nodes;
        }
        return $levels;
    }

    /**
     * Index nodes by the policies they expect, each node once under each of its expected policies, in order.
     *
     * @param list<PolicyNode> $nodes
     *
     * @return array<string, array<int, PolicyNode>>
     */
    private function indexByExpectedPolicy(array $nodes): array
    {
        $index = [];
        foreach ($nodes as $position => $node) {
            $expected = $node->expectedPolicies();
            $this->step(count($expected));
            foreach ($expected as $oid) {
                $index[$oid][$position] = $node;
            }
        }
        return $index;
    }

    /**
     * Get the valid policy node set as specified in spec 6.1.5.(g)(iii)1.
     *
     * @return PolicyNode[]
     */
    private function validPolicyNodeSet(): array
    {
        // 1. Determine the set of policy nodes whose parent nodes have
        // a valid_policy of anyPolicy. This is the valid_policy_node_set.
        $set = [];
        if ($this->root === null) {
            return $set;
        }
        // walk down from the root through the nodes whose ancestors all have
        // the valid_policy anyPolicy: their children make up the set
        $nodes = $this->root->isAnyPolicy() ? [$this->root] : [];
        while (count($nodes) !== 0) {
            $children = self::gatherChildren($nodes);
            $this->step(count($children));
            $nodes = [];
            foreach ($children as $child) {
                $set[] = $child;
                if ($child->isAnyPolicy()) {
                    $nodes[] = $child;
                }
            }
        }
        return $set;
    }

    /**
     * Get the first node with the valid_policy anyPolicy.
     *
     * @param PolicyNode[] $nodes
     */
    private static function firstAnyPolicyNode(array $nodes): ?PolicyNode
    {
        foreach ($nodes as $node) {
            if ($node->isAnyPolicy()) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Gather all children of given nodes to a flattened array.
     *
     * @param PolicyNode[] $nodes
     *
     * @return list<PolicyNode>
     */
    private static function gatherChildren(array $nodes): array
    {
        $children = [];
        foreach ($nodes as $node) {
            foreach ($node->children() as $child) {
                $children[] = $child;
            }
        }
        return $children;
    }
}
