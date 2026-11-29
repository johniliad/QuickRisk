import { DisclaimerBlock, PrivacyNotice } from '@/components/layout/DisclaimerBlock';
import { PageShell, SectionHeading } from '@/components/layout/SectionHeading';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { publicModel } from '@/model';

/**
 * Methodology view.
 *
 * Explains why the five scenarios were chosen, what is borrowed from FAIR, what is
 * simplified, how answers become posterior evidence, how the simulation works, what the percentiles
 * mean, why uncertainty matters, how the model is versioned and what is out of scope.
 * The disclaimer is repeated here, as required.
 */
export function MethodologyView() {
  const {
    methodology,
    terminology,
    outOfScope,
    evidenceSources,
    limitations,
    positioning,
    confidenceNotice,
    annualisationNotice,
  } = publicModel.content;
  const { version } = publicModel;

  return (
    <PageShell>
      <SectionHeading
        as="h1"
        eyebrow="Methodology"
        title={methodology.title}
        lede={<p className="m-0">{methodology.summary}</p>}
      />

      <div className="mt-8 grid gap-8">
        <Card>
          <CardHeader>
            <CardTitle>How answers become posterior evidence</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-2 text-small text-muted">
            <p className="m-0">
              The likelihood question asks how often the scenario is attempted or contacted in a typical 12-month
              period, before considering whether your defences would stop it. That answer is “how often” (the
              technical name is threat event frequency). Your defences are applied separately and only once, so the
              same control is never counted twice.
            </p>
            <p className="m-0">
              Likelihood and impact-duration answers apply declared multipliers to a Bayesian reference-class
              posterior. The server jointly simulates {version.defaultIterations.toLocaleString('en-GB')} years:
              scenarios share each posterior draw, each scenario-year draws a Poisson count of material-loss events
              and a severity for every event, and annual totals are summarised both per scenario and as a joint
              portfolio.
            </p>
            <p className="m-0">
              The active posterior engine applies organisation-profile modifiers at their central modes rather than
              sampling the legacy triangular ranges. An Unknown likelihood answer keeps the reference rate as its centre
              and widens its dispersion in a mean-preserving form rather than inventing a synthetic mixture; it lowers
              the input-confidence rating without deliberately shifting the expected rate. An optional material-loss event count can reweight the shared posterior particles
              through a reliability-weighted Poisson power likelihood. Headline annual exposure is integrated exactly over the weighted
              particles; the simulated mean is disclosed as a numerical check.
            </p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{annualisationNotice.title}</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-2 text-small text-muted">
            <p className="m-0">{annualisationNotice.statement}</p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{confidenceNotice.title}</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-2 text-small text-muted">
            <p className="m-0">{confidenceNotice.statement}</p>
            <ul className="m-0 grid gap-1 pl-5">
              {confidenceNotice.bullets.map((bullet) => (
                <li key={bullet.slice(0, 48)}>{bullet}</li>
              ))}
            </ul>
          </CardContent>
        </Card>

        {methodology.sections.map((section) => (
          <section key={section.id} className="grid gap-2" aria-labelledby={`methodology-${section.id}`}>
            <h2
              id={`methodology-${section.id}`}
              className="m-0 text-section font-semibold text-heading"
            >
              {section.heading}
            </h2>
            {(section.paragraphs ?? []).map((paragraph) => (
              <p key={paragraph.slice(0, 48)} className="m-0 max-w-[52rem] text-ink">
                {paragraph}
              </p>
            ))}
            {(section.bullets ?? []).length === 0 ? null : (
              <ul className="m-0 grid max-w-[52rem] gap-1 pl-5 text-ink">
                {(section.bullets ?? []).map((bullet) => (
                  <li key={bullet.slice(0, 48)}>{bullet}</li>
                ))}
              </ul>
            )}
          </section>
        ))}

        <section className="grid gap-3" aria-labelledby="glossary-heading">
          <h2 id="glossary-heading" className="m-0 text-section font-semibold text-heading">
            Glossary in plain language
          </h2>
          <p className="m-0 max-w-[52rem] text-small text-muted">{terminology.intro}</p>
          <dl className="m-0 grid gap-3 md:grid-cols-2">
            {terminology.terms.map((entry) => (
              <div key={entry.term} className="rounded-card border border-border p-3">
                <dt className="font-semibold text-heading">{entry.term}</dt>
                <dd className="m-0 text-small text-muted">{entry.plain}</dd>
              </div>
            ))}
          </dl>
        </section>

        <section className="grid gap-3" aria-labelledby="limitations-heading">
          <h2 id="limitations-heading" className="m-0 text-section font-semibold text-heading">
            {limitations.title}
          </h2>
          <ul className="m-0 grid max-w-[52rem] gap-1 pl-5">
            {limitations.items.map((item) => (
              <li key={item.slice(0, 48)}>{item}</li>
            ))}
          </ul>
        </section>

        <section className="grid gap-3" aria-labelledby="out-of-scope-heading">
          <h2 id="out-of-scope-heading" className="m-0 text-section font-semibold text-heading">
            Explicitly out of scope
          </h2>
          <ul className="m-0 grid max-w-[52rem] gap-1 pl-5">
            {outOfScope.map((item) => (
              <li key={item.slice(0, 48)}>{item}</li>
            ))}
          </ul>
        </section>

        <section className="grid gap-3" aria-labelledby="evidence-heading">
          <h2 id="evidence-heading" className="m-0 text-section font-semibold text-heading">
            Contextual evidence sources
          </h2>
          <ul className="m-0 grid max-w-[52rem] gap-2 pl-5 text-small">
            {evidenceSources.map((source) => (
              <li key={source.url}>
                <a href={source.url} rel="noopener noreferrer" target="_blank">
                  {source.name}
                </a>{' '}
                <span className="text-muted">
                  — {source.publisher}. {source.note}
                </span>
              </li>
            ))}
          </ul>
          <p className="m-0 max-w-[52rem] text-small">
            <a className="text-accent-strong underline" href={`${import.meta.env.BASE_URL}evidence-atlas.json`}>
              Open the machine-checkable evidence atlas
            </a>{' '}
            <span className="text-muted">
              for source roles, permitted and prohibited uses, observation windows, populations,
              transportability limits and evidence-file hashes.
            </span>
          </p>
          <p className="m-0 max-w-[52rem] text-micro text-muted">
            {positioning.attribution.before}
            <a className="text-accent-strong underline" href={positioning.attribution.url}>
              {positioning.attribution.name}
            </a>
            {positioning.attribution.after}
          </p>
        </section>

        <section className="grid gap-3" aria-labelledby="versioning-heading">
          <h2 id="versioning-heading" className="m-0 text-section font-semibold text-heading">
            Active model version
          </h2>
          <ul className="m-0 grid gap-1 pl-5 text-small">
            <li>Model identifier: {version.modelId}</li>
            <li>Model version: {version.modelVersion}</li>
            <li>Schema version: {version.schemaVersion}</li>
            <li>Calibration version: {version.calibrationVersion}</li>
            <li>Methodology version: {version.methodologyVersion}</li>
            <li>Disclaimer version: {version.disclaimerVersion}</li>
            <li>Default simulation: {version.defaultIterations.toLocaleString('en-GB')} joint simulated years</li>
            <li>Retention mode: {version.retentionMode}</li>
          </ul>
        </section>

        <PrivacyNotice showDetail />
        <DisclaimerBlock />
      </div>
    </PageShell>
  );
}
