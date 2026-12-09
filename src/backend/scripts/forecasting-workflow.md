# RetailMind Forecasting Workflow

Ang order sa notes nagsunod sa Administrator → Forecasting sidebar.
Sa VS Code, i-set ang language mode sa Markdown, dayon ablihi ang Markdown Preview (`Ctrl+Shift+V`) para ma-click ang links.

Ang agi sa Store data: CSV → demand history → eligible products → RFR training → analytics → approval → daily forecast → exceptions.

## Menu

- Administrator menu ug order sa pito ka pages. [sidebar.php · linya 247](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/sidebar.php:247:1)
- Super Administrator menu. [sidebar.php · linya 230](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/sidebar.php:230:1)
- Shared links sulod sa Forecasting pages. [forecast_ui.php · linya 30](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_ui.php:30:1)

## 1. Import Sales History

- Page nga modawat sa CSV ug mo-handle sa preview ug confirm. [forecast_import.php · linya 26](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/system_administrator/forecast_import.php:26:1)
- I-parse ang CSV. [ForecastHistoryImportService.php · linya 33](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Services/ForecastHistoryImportService.php:33:1)
- I-check ang duplicates ug conflicts. [ForecastHistoryImportService.php · linya 72](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Services/ForecastHistoryImportService.php:72:1)
- I-save ang history sa forecast_sales_imports. [ForecastHistoryImportService.php · linya 98](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Services/ForecastHistoryImportService.php:98:1)

## 2. Data Readiness

- Page nga motawag sa get_forecasting_readiness(). [data_readiness.php · linya 8](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/data_readiness.php:8:1)
- Helper nga motawag sa ForecastReadinessQuery::rows(). [functions.php · linya 281](vscode://file/C:/xampp/htdocs/retailmind/src/backend/includes/functions.php:281:1)
- I-build ang readiness rows kada product. [ForecastReadinessQuery.php · linya 80](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastReadinessQuery.php:80:1)
- I-load ang observed demand history. [DemandHistoryService.php · linya 494](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/DemandHistoryService.php:494:1)
- I-check ang 140 usable days, feature window, ug tulo ka 28-day holdouts. [StoreTrainingEligibilityService.php · linya 202](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/StoreTrainingEligibilityService.php:202:1)

## 3. Model Training

- Manual request nga mo-queue og model_retraining. [ml_settings.php · linya 76](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/system_administrator/ml_settings.php:76:1)
- Overview sa Model Training page. [ml_settings.php · linya 201](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/system_administrator/ml_settings.php:201:1)
- PHP service nga mo-queue sa job. [MlJobService.php · linya 34](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Services/MlJobService.php:34:1)
- Worker nga mo-claim sa queued job. [ml_worker.py · linya 115](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:115:1)
- Worker nga modispatch sa model_retraining. [ml_worker.py · linya 185](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:185:1)
- I-load ang history gamit ang training=True ug tawagon ang train_and_evaluate(). [ml_worker.py · linya 423](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:423:1)
- PHP exporter nga motawag sa getTrainingHistory(). [export_demand_history.php · linya 28](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/export_demand_history.php:28:1)
- I-filter ang demand history sa eligible products. [DemandHistoryService.php · linya 571](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/DemandHistoryService.php:571:1)
- I-build ang feature matrix. [feature_pipeline.py · linya 71](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:71:1)
- I-build ang training rows. [feature_pipeline.py · linya 226](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:226:1)
- I-create ang RandomForestRegressor. [feature_pipeline.py · linya 279](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:279:1)
- Actual training gamit ang model.fit(rows[FEATURE_COLUMNS], rows.units_sold). [feature_pipeline.py · linya 281](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:281:1)
- I-evaluate gamit ang chronological holdouts. [feature_pipeline.py · linya 284](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:284:1)
- I-fit ang final model gamit ang training rows. [feature_pipeline.py · linya 525](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/feature_pipeline.py:525:1)
- I-save ang metrics sa ml_model_evaluations. [ml_worker.py · linya 461](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:461:1)
- I-save ang run sa model_training_runs. [ml_worker.py · linya 491](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:491:1)
- I-save ang model isip .joblib artifact. [ml_worker.py · linya 504](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:504:1)
- Training Configuration nga mo-save sa weekly schedule. [training_configuration.php · linya 92](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/system_administrator/training_configuration.php:92:1)
- I-save ang Candidate Error Limits. [training_configuration.php · linya 144](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/system_administrator/training_configuration.php:144:1)
- Browser polling sa training progress. [model-training-progress.js · linya 14](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/assets/js/model-training-progress.js:14:1)

## 4. Forecast Analytics

- I-load ang completed training runs. [forecast_analytics.php · linya 34](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_analytics.php:34:1)
- I-load ang candidate metrics. [forecast_analytics.php · linya 77](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_analytics.php:77:1)
- I-load ang actual-vs-forecast evidence. [forecast_analytics.php · linya 90](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_analytics.php:90:1)
- I-check ang WAPE batok sa limit ug seasonal baseline. [CandidateEvaluationService.php · linya 55](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/CandidateEvaluationService.php:55:1)
- Forecast Analytics chart JavaScript. [forecast-analytics-chart.js · linya 1](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/assets/js/forecast-analytics-chart.js:1:1)
- Forecast Analytics stylesheet. [forecast-analytics.css · linya 1](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/assets/css/forecast-analytics.css:1:1)

## 5. Model Review & Approval

- Page actions para sa approve, replace, reject, rollback, suspend, ug resume. [model_review.php · linya 28](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/administrator/model_review.php:28:1)
- I-load ang review summary. [model_review.php · linya 94](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/administrator/model_review.php:94:1)
- I-render ang product coverage. [model_review.php · linya 286](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/administrator/model_review.php:286:1)
- Ipakita ang scheduler health. [model_review.php · linya 319](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/administrator/model_review.php:319:1)
- I-check ang candidate observation progress. [CandidateEvaluationService.php · linya 282](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/CandidateEvaluationService.php:282:1)
- I-validate ang model activation readiness. [StoreModelGovernanceService.php · linya 419](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/StoreModelGovernanceService.php:419:1)
- I-activate ang approved model. [StoreModelGovernanceService.php · linya 524](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/StoreModelGovernanceService.php:524:1)
- I-queue ang unang operational forecast human sa approval. [StoreModelGovernanceService.php · linya 589](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/StoreModelGovernanceService.php:589:1)

## 6. Demand Forecast

- Generate action nga mo-queue og forecast_generation. [predictions.php · linya 20](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/predictions.php:20:1)
- I-load ang forecast coverage sa page. [predictions.php · linya 36](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/predictions.php:36:1)
- Worker entry point sa daily forecast generation. [ml_worker.py · linya 344](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:344:1)
- I-load ang approved .joblib model. [ml_worker.py · linya 363](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:363:1)
- I-predict ang future units gamit ang model.predict(). [ml_worker.py · linya 379](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:379:1)
- I-save ang generated forecasts sa demand_forecasts. [ml_worker.py · linya 396](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/ml_worker.py:396:1)
- I-compute ang forecast coverage. [DemandForecastService.php · linya 340](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/DemandForecastService.php:340:1)
- I-aggregate ang saved forecasts. [ForecastAggregateReader.php · linya 38](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastAggregateReader.php:38:1)
- I-check kung magamit ang forecast. [ForecastUsability.php · linya 43](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastUsability.php:43:1)
- Forecast ug stock chart. [forecast_stock_chart.php · linya 1](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_stock_chart.php:1:1)

## 7. Forecast Exceptions

- I-load ug i-filter ang excluded products. [forecast_exceptions.php · linya 18](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_exceptions.php:18:1)
- Ipakita ang Products to review. [forecast_exceptions.php · linya 126](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_exceptions.php:126:1)
- Basahon ang Recent decisions gikan sa forecast_decisions. [forecast_exceptions.php · linya 36](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_exceptions.php:36:1)
- I-build ang operational notices ug exclusion reasons. [DemandForecastService.php · linya 539](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/DemandForecastService.php:539:1)
- Gamiton ang stock-rule quantity kung mao ang basis sa replenishment. [ReplenishmentQueueService.php · linya 127](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ReplenishmentQueueService.php:127:1)

## Automatic jobs ug Historical Replay

- Scheduler entry point. [run_scheduler.php · linya 45](vscode://file/C:/xampp/htdocs/retailmind/src/backend/scripts/run_scheduler.php:45:1)
- Daily forecast gamit ang approved model. [ForecastingSchedulerService.php · linya 185](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastingSchedulerService.php:185:1)
- Scheduled candidate observation. [ForecastingSchedulerService.php · linya 252](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastingSchedulerService.php:252:1)
- Weekly model retraining. [ForecastingSchedulerService.php · linya 463](vscode://file/C:/xampp/htdocs/retailmind/src/backend/app/Forecasting/ForecastingSchedulerService.php:463:1)
- Historical Replay para sa demo evidence. [forecast_replay.php · linya 9](vscode://file/C:/xampp/htdocs/retailmind/src/frontend/components/report/forecast_replay.php:9:1)
