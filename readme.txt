=== Logicoo Form Quiz & Survey Metrics ===
Contributors: logicoo
Tags: survey, quiz, nps, form analytics, questionnaire
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Survey results, quiz analytics and lead conversion for Logicoo Form: charts, per-question stats and exports, computed on your own server.

== Description ==

Add-on for the Logicoo Form plugin. It turns the entries of your forms into clear reports: how many people chose each answer, your Net Promoter Score, how many entries became leads, and which quiz questions are too easy, too hard or need a review. It also adds two survey fields: Net Promoter Score and Likert scale.

Requires Logicoo Form 1.13.0 or later. With an older Logicoo Form the add-on does not start and shows a notice.

Everything is calculated on your own server from the entries you already have: no external service, no account, no cookies and no scripts added to your pages. Metrics are off until you turn them on for the site, and then for each form you want to analyze. Entries received before that are counted too.

= Survey results =

* Results for radio buttons, dropdowns, checkboxes, star ratings, Net Promoter Score and Likert scale questions, also inside repeating groups.
* For each option, the number of respondents and the percentage of those who answered. Blank answers and questions the visitor did not see are counted apart, so they never distort the percentages.
* Average and median for ratings and Likert statements; promoters, passives and detractors for the Net Promoter Score.
* Last 7, 30 or 90 days, last 12 months, a custom range or all time, with an optional comparison with the previous period.
* An optional margin of error (95%) for each percentage, and a clear notice when the sample is small.
* Bar charts, or donut charts for single-choice questions. Every chart has its own table, so nobody depends on colors to read it.
* Hide the questions you do not need: their data are kept and come back when you show them again.

= New fields for your surveys =

* Net Promoter Score: the 0 to 10 question, with your own texts under the two ends.
* Likert scale: several statements rated on the same scale, shown as a grid on wide screens and one statement after the other on phones.
* Both work without JavaScript, with the keyboard and with screen readers, and are checked on the server.

= Lead conversion =

* Decide what a lead is for each form, with the same conditions as Logicoo Form notifications: the email field is filled in, consent is checked, a certain answer is chosen…
* Completions, leads and conversion rate for each period.
* Conversion for each answer: see which choices bring more leads, also for each choice of a Likert statement.
* Change the rule whenever you want: existing entries are recalculated in the background.

= Quiz analytics =

With the free add-on Logicoo Form Quizzes & Scoring 1.1.0 or later, forms with a quiz also have a "Quiz results" tab:

* Attempts, average and median score, pass rate, score distribution, score bands, outcomes and profiles.
* For each question, the share of correct, partly correct and wrong answers, and the most common wrong answer.
* Difficulty and discrimination of each question: discrimination tells you whether a question separates those who know the subject from those who do not.
* "Questions to review": the ones that strong respondents get wrong more often than the others, often because of a wrong answer key or an ambiguous text.
* Leads for each outcome and score band.

= Reports you can trust =

* Rename or move an option and it keeps its answers. Removed options and removed questions stay in the report, marked as such.
* Edited, deleted, pending and cancelled entries are handled automatically: the report counts completed entries only.
* A daily check compares the metrics with the entries and tells you in Site Health if they differ. "Rebuild metrics" recalculates a form from its entries in the background.
* Made for large forms too: tested with 100,000 entries in one form.

= Export, print and entry details =

* "Download CSV" exports the report you are looking at, with its period, comparison, margins of error and leads.
* "Print" gives a clean version of the report, without the WordPress menus.
* The details of each entry show whether it is a lead, with a link to the report.

= Multilingual sites and multisite =

* With Polylang, WPML or TranslatePress, the texts of the Net Promoter Score and Likert scale fields are translated like the other texts of the form, while the report counts all the languages together.
* On a multisite network each site has its own data and settings.

No tracking or telemetry. Translations from translate.wordpress.org.

== Frequently Asked Questions ==

= Do I need Logicoo Form? =

Yes. The add-on needs Logicoo Form 1.13.0 or later, installed and active.

= Do I need Quizzes & Scoring? =

Only for quiz analytics, which need Logicoo Form Quizzes & Scoring 1.1.0 or later. Survey results, the Net Promoter Score and Likert scale fields and lead conversion work without it.

= Where do I see the results? =

In Logicoo Form > Metrics. First turn on metrics for the site on that page, then turn on "Quiz & survey metrics" in the Features settings of each form you want to analyze.

= Are the entries I already have counted? =

Yes. When you turn on metrics for a form, its saved entries are counted in the background and the page shows the progress.

= Which questions are analyzed? =

Radio buttons, dropdowns, checkboxes, star ratings, Net Promoter Score and Likert scales. Text, numbers, dates and other free answers are not summarized: read them in Entries.

= Does it slow down my forms? =

The add-on adds no scripts to your pages. The Net Promoter Score and Likert scale fields load only a small stylesheet, on the pages that contain them. When an entry is saved, the server also records its answers for the report, which takes a few milliseconds.

= Can visitors see the results? =

No. Reports are only in the WordPress admin area, for the people who can manage Logicoo Form (administrators by default).

= Does it count visits and abandoned forms? =

No. It analyzes saved entries: the conversion rate is the share of completed entries that match your lead rule. It does not track visitors.

= Which personal data does it keep? =

For each entry of the forms with metrics: its date and status, the choices, ratings and scores, the quiz results and whether it is a lead. They are linked to the entry by its ID; text fields, email addresses and IP addresses are not copied. They are deleted together with the entry, also with Tools > Erase Personal Data. A suggested text for your privacy policy is included.

= What happens if I deactivate the add-on? =

Nothing is deleted, and forms without its fields keep working as before. A form that contains a Net Promoter Score or Likert scale field cannot be sent while the add-on is inactive, so that no answer is lost without you knowing: visitors see a short notice, and Logicoo Form warns you in the admin area. Remove those fields before you deactivate the add-on for good.

= What happens when I delete the add-on? =

By default its tables and settings are removed. To keep them, tick "Keep metrics data when the plugin is deleted" in Logicoo Form > Metrics before deleting it. Your form entries are never touched.

= Where can I get support? =

Please use the support form on our website: https://logicoo.dev/wordpress-solutions/logicoo-form-support/ — short questions are also welcome in the WordPress.org support forum.

== Screenshots ==

1. The report of a survey: completions, leads and conversion rate, then the Net Promoter Score, compared with the previous period.
2. A Likert scale in the report: each statement with its distribution, average and median.
3. Single and multiple choice questions: respondents, percentages, change and how many became leads.
4. Quiz results: attempts, scores, pass rate, score distribution, bands and outcomes.
5. Each question of a quiz: correct answers, difficulty, discrimination and "Questions to review". Here the quiz marks the wrong answer as correct, and the report shows it.
6. A survey with the Net Promoter Score and Likert scale fields, as visitors see it.
7. The "Quiz & survey metrics" box in the form editor: the lead rule and the questions in the report.
8. Logicoo Form > Metrics: the forms with metrics and the settings of the site.

== External services ==

The add-on does not contact any external service. All figures are calculated on your server from the entries saved by Logicoo Form.

== Installation ==

1. Install and activate the Logicoo Form plugin (1.13.0 or later).
2. Install and activate this add-on.
3. Open Logicoo Form > Metrics, tick "Turn on metrics for this site" and save.
4. Edit a form, turn on "Quiz & survey metrics" in its Features settings and update the form.
5. Optional: in the "Quiz & survey metrics" box of the form, set the lead rule and choose which questions appear in the report.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release. Requires Logicoo Form 1.13.0 or later.
